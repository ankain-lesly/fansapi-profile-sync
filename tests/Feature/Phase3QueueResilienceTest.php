<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\LegacyBrokenSyncProfileAction;
use App\Actions\SyncProfileAction;
use App\Clients\ProfileSource;
use App\Data\UpstreamResponse;
use App\Jobs\Middleware\IsolateAccountRateLimits;
use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class Phase3QueueResilienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_429_without_retry_after_releases_with_randomized_jitter_and_stops_at_retry_cap(): void
    {
        config([
            'fansapi.queue.max_429_retries' => 3,
            'fansapi.queue.jitter_min_seconds' => 1,
            'fansapi.queue.jitter_max_seconds' => 3,
            'fansapi.queue.account_cooldown_seconds' => 2,
        ]);

        $profile = $this->seedProfile('account-burst', 'madison420ivy', likes: 120000, revision: 10);
        $profile->forceFill(['refresh_queued_at' => now()])->save();

        // Attempt 1 -> released with jitter, cooldown set, refresh_queued_at still set.
        [$job1, $sync, $legacy] = $this->makeJobWithAttempt($profile->id, 'http_429_no_retry_after', attempt: 1);
        $job1->handle($sync, $legacy);

        $job1->assertReleased();
        $this->assertTrue(Cache::has(IsolateAccountRateLimits::cooldownKey($profile->account_id)));
        $this->assertSame(120000, $profile->fresh()->likes);
        $this->assertNotNull($profile->fresh()->refresh_queued_at);
        $this->assertDatabaseHas('sync_attempts', [
            'profile_id' => $profile->id,
            'status' => 'retried',
            'http_status' => 429,
            'error_code' => 'http_429',
        ]);

        // Attempt 3 (at max_429_retries cap) -> stops retrying, clears pending marker, preserves valid data.
        [$job3, $sync, $legacy] = $this->makeJobWithAttempt($profile->id, 'http_429_no_retry_after', attempt: 3);
        $job3->handle($sync, $legacy);

        $job3->assertNotReleased();
        $this->assertSame(120000, $profile->fresh()->likes);
        $this->assertSame(10, $profile->fresh()->revision);
        $this->assertNull($profile->fresh()->refresh_queued_at);
    }

    public function test_5xx_and_timeout_errors_retry_with_bounded_backoff_and_preserve_valid_data(): void
    {
        config(['fansapi.queue.max_transient_retries' => 3]);

        $profile = $this->seedProfile('account-burst', 'creator_500', likes: 120000, revision: 10);

        // HTTP 500 empty body on attempt 1 -> released with bounded backoff.
        [$job1, $sync, $legacy] = $this->makeJobWithAttempt($profile->id, 'http_500_empty_body', attempt: 1);
        $job1->handle($sync, $legacy);

        $job1->assertReleased();
        $this->assertSame(120000, $profile->fresh()->likes);

        // HTTP 500 empty body on attempt 3 (at retry cap) -> stops retrying, data preserved.
        [$job3, $sync, $legacy] = $this->makeJobWithAttempt($profile->id, 'http_500_empty_body', attempt: 3);
        $job3->handle($sync, $legacy);

        $job3->assertNotReleased();
        $this->assertSame(120000, $profile->fresh()->likes);

        // Upstream timeout (504) on attempt 1 -> released with bounded backoff.
        $this->app->instance(ProfileSource::class, new class implements ProfileSource
        {
            public function fetch(string $accountSlug, string $handle, ?string $fixture = null): UpstreamResponse
            {
                return new UpstreamResponse(statusCode: 504, headers: [], rawBody: '', json: null);
            }
        });

        [$timeoutJob, $timeoutSync, $timeoutLegacy] = $this->makeJobWithAttempt($profile->id, null, attempt: 1);
        $timeoutJob->handle($timeoutSync, $timeoutLegacy);

        $timeoutJob->assertReleased();
        $this->assertSame(120000, $profile->fresh()->likes);
    }

    public function test_permanent_failures_fail_fast_without_retrying_and_preserve_valid_data(): void
    {
        foreach (['likes_missing', 'likes_negative', 'likes_non_numeric'] as $fixture) {
            $profile = $this->seedProfile('account-alpha', 'perm_'.$fixture, likes: 120000, revision: 10);
            $profile->forceFill(['refresh_queued_at' => now()])->save();

            [$job, $sync, $legacy] = $this->makeJobWithAttempt($profile->id, $fixture, attempt: 1);
            $job->handle($sync, $legacy);

            $job->assertNotReleased();
            $this->assertSame(120000, $profile->fresh()->likes);
            $this->assertSame(10, $profile->fresh()->revision);
            $this->assertNull($profile->fresh()->refresh_queued_at);
            $this->assertNotNull($profile->fresh()->last_failed_at);
        }
    }

    public function test_noisy_neighbor_account_cooldown_isolates_burst_account_while_healthy_account_succeeds(): void
    {
        $burstProfile = $this->seedProfile('account-burst', 'madison420ivy', likes: 120000, revision: 10);
        $healthyProfile = $this->seedProfile('account-healthy', 'healthy_creator', likes: 120000, revision: 10);

        // Trigger cooldown on account-burst.
        Cache::put(IsolateAccountRateLimits::cooldownKey($burstProfile->account_id), true, now()->addSeconds(10));

        $middleware = new IsolateAccountRateLimits;

        // Burst account job is released immediately by middleware without executing handler.
        [$burstJob] = $this->makeJobWithAttempt($burstProfile->id, 'http_429_no_retry_after', attempt: 1);
        $burstExecuted = false;
        $middleware->handle($burstJob, static function () use (&$burstExecuted): void {
            $burstExecuted = true;
        });

        $this->assertFalse($burstExecuted);
        $burstJob->assertReleased();

        // Healthy account job passes straight through middleware and refreshes cleanly.
        [$healthyJob, $sync, $legacy] = $this->makeJobWithAttempt($healthyProfile->id, 'new_format_valid', attempt: 1);
        $healthyExecuted = false;
        $middleware->handle($healthyJob, static function (RefreshProfileJob $job) use (&$healthyExecuted, $sync, $legacy): void {
            $healthyExecuted = true;
            $job->handle($sync, $legacy);
        });

        $this->assertTrue($healthyExecuted);
        $healthyJob->assertNotReleased();
        $this->assertSame(121000, $healthyProfile->fresh()->likes);
        $this->assertSame(11, $healthyProfile->fresh()->revision);
    }

    public function test_rate_limited_account_recovers_once_cooldown_clears(): void
    {
        $burstProfile = $this->seedProfile('account-burst', 'madison420ivy', likes: 120000, revision: 10);

        // Hit 429 first -> cooldown set, data preserved.
        [$job429, $sync, $legacy] = $this->makeJobWithAttempt($burstProfile->id, 'http_429_no_retry_after', attempt: 1);
        $job429->handle($sync, $legacy);

        $this->assertTrue(Cache::has(IsolateAccountRateLimits::cooldownKey($burstProfile->account_id)));
        $this->assertSame(120000, $burstProfile->fresh()->likes);

        // Cooldown expires / clears -> subsequent valid response recovers cleanly.
        Cache::forget(IsolateAccountRateLimits::cooldownKey($burstProfile->account_id));

        $middleware = new IsolateAccountRateLimits;
        [$recoveryJob, $sync, $legacy] = $this->makeJobWithAttempt($burstProfile->id, 'new_format_valid', attempt: 2);
        $middleware->handle($recoveryJob, static function (RefreshProfileJob $job) use ($sync, $legacy): void {
            $job->handle($sync, $legacy);
        });

        $burstProfile->refresh();

        $recoveryJob->assertNotReleased();
        $this->assertSame(121000, $burstProfile->likes);
        $this->assertSame(11, $burstProfile->revision);
        $this->assertNull($burstProfile->last_failed_at);
        $this->assertNull($burstProfile->last_error_code);
        $this->assertNotNull($burstProfile->last_succeeded_at);
    }

    public function test_worker_crash_replay_after_database_write_is_idempotent(): void
    {
        $profile = $this->seedProfile('account-alpha', 'madison420ivy', likes: 120000, revision: 10);

        // 1. Original worker executes DB write (likes=121000, revision=11) then dies before Redis ACK.
        [$firstJob, $sync, $legacy] = $this->makeJobWithAttempt($profile->id, 'new_format_valid', attempt: 1);
        $firstJob->handle($sync, $legacy);

        $profile->refresh();
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);

        // 2. Redis redelivers the exact same job payload (attempt 2) after retry_after.
        [$replayedJob, $sync, $legacy] = $this->makeJobWithAttempt($profile->id, 'new_format_valid', attempt: 2);
        $replayedJob->handle($sync, $legacy);

        // 3. Even a delayed older revision (rev 10) replayed afterward cannot regress state.
        [$staleReplay, $sync, $legacy] = $this->makeJobWithAttempt($profile->id, 'old_format_valid', attempt: 3);
        $staleReplay->handle($sync, $legacy);

        $profile->refresh();

        $this->assertSame(1, Profile::where('account_id', $profile->account_id)->where('handle', 'madison420ivy')->count());
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertNull($profile->last_failed_at);
    }

    /**
     * @return array{0: RefreshProfileJob, 1: SyncProfileAction, 2: LegacyBrokenSyncProfileAction}
     */
    private function makeJobWithAttempt(int $profileId, ?string $fixture, int $attempt): array
    {
        $job = (new RefreshProfileJob(
            profileId: $profileId,
            mode: 'fixed',
            fixture: $fixture,
        ))->withFakeQueueInteractions();

        // Advance fake job attempts counter to the desired attempt number.
        $reflection = new \ReflectionProperty($job->job, 'attempts');
        $reflection->setValue($job->job, $attempt);

        /** @var SyncProfileAction $sync */
        $sync = $this->app->make(SyncProfileAction::class);
        /** @var LegacyBrokenSyncProfileAction $legacy */
        $legacy = $this->app->make(LegacyBrokenSyncProfileAction::class);

        return [$job, $sync, $legacy];
    }

    private function seedProfile(string $accountSlug, string $handle, int $likes, int $revision): Profile
    {
        $account = Account::firstOrCreate(
            ['slug' => $accountSlug],
            ['name' => ucfirst(str_replace('-', ' ', $accountSlug))]
        );

        return Profile::create([
            'account_id' => $account->id,
            'handle' => $handle,
            'display_name' => $handle,
            'likes' => $likes,
            'revision' => $revision,
        ]);
    }
}
