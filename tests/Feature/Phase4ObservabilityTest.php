<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\LegacyBrokenSyncProfileAction;
use App\Actions\SyncProfileAction;
use App\Clients\OnlyFansHttpProfileSource;
use App\Clients\ProfileSource;
use App\Jobs\Middleware\IsolateAccountRateLimits;
use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class Phase4ObservabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_logs_correlate_account_profile_job_and_attempt_across_failure_cooldown_and_recovery_without_secrets(): void
    {
        config([
            'fansapi.upstream.app_token' => 'secret-app-token-value',
            'fansapi.upstream.sign' => 'secret-sign-value',
            'fansapi.upstream.x_bc' => 'secret-xbc-value',
            'fansapi.queue.account_cooldown_seconds' => 5,
        ]);

        $capturedLogs = [];
        Log::listen(static function ($entry) use (&$capturedLogs): void {
            $capturedLogs[] = [
                'level' => $entry->level,
                'message' => $entry->message,
                'context' => $entry->context,
            ];
        });

        Http::fake([
            'https://onlyfans.com/api2/v2/users/madison420ivy' => Http::sequence()
                ->push(['error' => 'rate_limited'], 429, ['Set-Cookie' => 'sess=top-secret-cookie-value'])
                ->push(['profile' => ['likes' => 121000], 'revision' => 11], 200, ['Set-Cookie' => 'sess=top-secret-cookie-value']),
        ]);

        $account = Account::create(['slug' => 'account-burst', 'name' => 'Account Burst']);
        $profile = Profile::create([
            'account_id' => $account->id,
            'handle' => 'madison420ivy',
            'display_name' => 'Madison Ivy',
            'likes' => 120000,
            'revision' => 10,
        ]);

        $this->app->bind(ProfileSource::class, OnlyFansHttpProfileSource::class);

        /** @var SyncProfileAction $sync */
        $sync = $this->app->make(SyncProfileAction::class);
        /** @var LegacyBrokenSyncProfileAction $legacy */
        $legacy = $this->app->make(LegacyBrokenSyncProfileAction::class);

        // 1. Failure (HTTP 429) triggers retry scheduling and per-account cooldown.
        $job1 = (new RefreshProfileJob($profile->id, 'fixed'))->withFakeQueueInteractions();
        $job1->handle($sync, $legacy);

        // 2. Cooldown middleware releases a queued burst job with consistent correlation keys.
        $middleware = new IsolateAccountRateLimits;
        $job2 = (new RefreshProfileJob($profile->id, 'fixed'))->withFakeQueueInteractions();
        $middleware->handle($job2, static function (): void {});

        // 3. Cooldown clears -> recovery succeeds.
        Cache::forget(IsolateAccountRateLimits::cooldownKey($account->id));
        $job3 = (new RefreshProfileJob($profile->id, 'fixed'))->withFakeQueueInteractions();
        $job3->handle($sync, $legacy);

        $messages = array_column($capturedLogs, 'message');
        $this->assertContains('profile.refresh.failed', $messages);
        $this->assertContains('profile.refresh.retry_scheduled', $messages);
        $this->assertContains('profile.refresh.account_cooldown_released', $messages);
        $this->assertContains('profile.refresh.succeeded', $messages);

        // Every lifecycle log must correlate account, profile, job_id, and attempt.
        foreach ($capturedLogs as $entry) {
            if (! str_starts_with($entry['message'], 'profile.refresh.')) {
                continue;
            }

            $this->assertSame('account-burst', $entry['context']['account'] ?? null, "Missing account on {$entry['message']}");
            $this->assertSame('madison420ivy', $entry['context']['profile'] ?? null, "Missing profile on {$entry['message']}");
            $this->assertArrayHasKey('job_id', $entry['context'], "Missing job_id on {$entry['message']}");
            $this->assertArrayHasKey('attempt', $entry['context'], "Missing attempt on {$entry['message']}");
        }

        // Verify zero secrets ever appear in serialized logs.
        $serialized = json_encode($capturedLogs, JSON_THROW_ON_ERROR);
        foreach ([
            'secret-app-token-value',
            'secret-sign-value',
            'secret-xbc-value',
            'top-secret-cookie-value',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
    }

    public function test_workload_compare_command_renders_before_and_after_summary(): void
    {
        $this->artisan('fansapi:workload', ['--compare' => true])
            ->expectsOutputToContain('Before (legacy) vs After (fixed)')
            ->assertSuccessful();
    }
}
