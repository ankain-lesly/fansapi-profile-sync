<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\ScheduleProfileRefreshAction;
use App\Actions\SyncProfileAction;
use App\Clients\OnlyFansHttpProfileSource;
use App\Clients\ProfileSource;
use App\Data\UpstreamResponse;
use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class Phase2DataProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_low_ram_http_retrieval_for_madison420ivy_extracts_profile_and_scrubs_sensitive_headers(): void
    {
        Http::fake([
            'https://onlyfans.com/api2/v2/users/madison420ivy' => static fn () => Http::response([
                'username' => 'madison420ivy',
                'name' => 'Madison Ivy',
                'about' => 'Official creator profile',
                'favoritedCount' => 121500,
                'postsCount' => 412,
                'mediasCount' => 980,
                'subscribePrice' => 9.99,
                'isVerified' => true,
                'revision' => 12,
            ], 200, [
                'Content-Type' => 'application/json',
                'Set-Cookie' => 'sess=secret-token; HttpOnly',
            ]),
        ]);

        $profile = $this->seedProfile(likes: 120000, revision: 10);

        /** @var SyncProfileAction $sync */
        $sync = $this->app->make(SyncProfileAction::class);
        /** @var OnlyFansHttpProfileSource $httpSource */
        $httpSource = $this->app->make(OnlyFansHttpProfileSource::class);

        // Warm up Guzzle/PSR-7 class autoloading once so delta measures steady-state fetch RAM.
        $httpSource->fetch('account-alpha', 'madison420ivy');

        $memBefore = memory_get_usage(false);
        $attempt = $sync->execute($profile, sourceOverride: $httpSource);
        $memDeltaBytes = memory_get_usage(false) - $memBefore;

        $profile->refresh();

        $this->assertSame('succeeded', $attempt->status);
        $this->assertSame(121500, $profile->likes);
        $this->assertSame(12, $profile->revision);
        $this->assertSame('Madison Ivy', $profile->display_name);
        $this->assertSame('Official creator profile', $profile->bio);
        $this->assertSame(412, $profile->metadata['posts_count'] ?? null);
        $this->assertTrue($profile->metadata['is_verified'] ?? false);
        $this->assertLessThan(512 * 1024, $memDeltaBytes);

        // Verify sensitive headers are scrubbed on direct fetch.
        $rawResponse = $httpSource->fetch('account-alpha', 'madison420ivy');
        $this->assertArrayNotHasKey('Set-Cookie', $rawResponse->headers);
    }

    public function test_http_client_rejects_oversized_response_beyond_low_ram_byte_cap(): void
    {
        config(['fansapi.upstream.max_body_bytes' => 1024]);

        Http::fake([
            'https://onlyfans.com/api2/v2/users/madison420ivy' => Http::response(
                str_repeat('A', 4096),
                200,
                ['Content-Type' => 'application/json']
            ),
        ]);

        $profile = $this->seedProfile(likes: 120000, revision: 10);

        /** @var SyncProfileAction $sync */
        $sync = $this->app->make(SyncProfileAction::class);
        /** @var OnlyFansHttpProfileSource $httpSource */
        $httpSource = $this->app->make(OnlyFansHttpProfileSource::class);

        $attempt = $sync->execute($profile, sourceOverride: $httpSource);
        $profile->refresh();

        $this->assertSame('failed', $attempt->status);
        $this->assertSame(413, $attempt->http_status);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
    }

    public function test_accepts_old_and_new_payload_formats_and_updates_likes_and_revision(): void
    {
        $profile = $this->seedProfile(likes: null, revision: null);

        /** @var SyncProfileAction $sync */
        $sync = $this->app->make(SyncProfileAction::class);

        // Old format: likes: 120000, revision: 10
        $first = $sync->execute($profile, fixture: 'old_format_valid');
        $profile->refresh();

        $this->assertSame('succeeded', $first->status);
        $this->assertSame(120000, $profile->likes);
        $this->assertSame(10, $profile->revision);
        $this->assertNotNull($profile->last_attempted_at);
        $this->assertNotNull($profile->last_succeeded_at);
        $this->assertNull($profile->last_failed_at);

        // New format: profile.likes: 121000, revision: 11
        $second = $sync->execute($profile, fixture: 'new_format_valid');
        $profile->refresh();

        $this->assertSame('succeeded', $second->status);
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
    }

    public function test_explicit_zero_likes_is_valid_in_both_formats(): void
    {
        $profile = $this->seedProfile(likes: 120000, revision: 10);

        /** @var SyncProfileAction $sync */
        $sync = $this->app->make(SyncProfileAction::class);

        $attempt = $sync->execute($profile, fixture: 'likes_zero');
        $profile->refresh();

        $this->assertSame('succeeded', $attempt->status);
        $this->assertSame(0, $profile->likes);
        $this->assertSame(12, $profile->revision);

        // Also test nested profile.likes = 0.
        $nestedZeroSource = $this->inlineSource(new UpstreamResponse(
            statusCode: 200,
            headers: [],
            rawBody: '{"profile":{"likes":0},"revision":13}',
            json: ['profile' => ['likes' => 0], 'revision' => 13],
        ));

        $nestedAttempt = $sync->execute($profile, sourceOverride: $nestedZeroSource);
        $profile->refresh();

        $this->assertSame('succeeded', $nestedAttempt->status);
        $this->assertSame(0, $profile->likes);
        $this->assertSame(13, $profile->revision);
    }

    public function test_rejects_missing_negative_non_numeric_and_http_errors_without_erasing_valid_data(): void
    {
        $initialSuccess = Carbon::parse('2026-12-22 10:00:00');

        /** @var SyncProfileAction $sync */
        $sync = $this->app->make(SyncProfileAction::class);

        $invalidCases = [
            'likes_missing' => 'missing_likes',
            'likes_negative' => 'negative_likes',
            'likes_non_numeric' => 'non_numeric_likes',
            'http_429_no_retry_after' => 'http_429',
            'http_500_empty_body' => 'http_5xx',
        ];

        foreach ($invalidCases as $fixture => $expectedErrorCode) {
            $profile = $this->seedProfile(
                handle: 'creator_'.$fixture,
                likes: 120000,
                revision: 10,
                lastSucceededAt: $initialSuccess,
            );

            $attempt = $sync->execute($profile, fixture: $fixture);
            $profile->refresh();

            $this->assertSame('failed', $attempt->status, "Expected failed status for {$fixture}");
            $this->assertSame($expectedErrorCode, $attempt->error_code, "Unexpected error code for {$fixture}");
            $this->assertSame(120000, $profile->likes, "Likes must remain preserved for {$fixture}");
            $this->assertSame(10, $profile->revision, "Revision must remain preserved for {$fixture}");
            $this->assertTrue($profile->last_succeeded_at?->equalTo($initialSuccess), "last_succeeded_at must not change for {$fixture}");
            $this->assertNotNull($profile->last_attempted_at);
            $this->assertNotNull($profile->last_failed_at);
            $this->assertSame($expectedErrorCode, $profile->last_error_code);
        }

        // Also test explicit null, empty string, and boolean likes (tuple list avoids PHP key coercion).
        $inlineInvalidCases = [
            ['null', null, 'missing_likes'],
            ['empty_string', '', 'non_numeric_likes'],
            ['bool_true', true, 'non_numeric_likes'],
        ];

        foreach ($inlineInvalidCases as [$label, $value, $expectedCode]) {
            $profile = $this->seedProfile(
                handle: 'creator_inline_'.$label,
                likes: 120000,
                revision: 10,
                lastSucceededAt: $initialSuccess,
            );

            $source = $this->inlineSource(new UpstreamResponse(
                statusCode: 200,
                headers: [],
                rawBody: '{}',
                json: ['likes' => $value, 'revision' => 15],
            ));

            $attempt = $sync->execute($profile, sourceOverride: $source);
            $profile->refresh();

            $this->assertSame('failed', $attempt->status, "Expected failed status for {$label}");
            $this->assertSame($expectedCode, $attempt->error_code, "Unexpected error code for {$label}");
            $this->assertSame(120000, $profile->likes);
        }
    }

    public function test_duplicate_execution_does_not_create_duplicate_profiles(): void
    {
        $profile = $this->seedProfile(likes: 120000, revision: 10);

        /** @var SyncProfileAction $sync */
        $sync = $this->app->make(SyncProfileAction::class);

        $sync->execute($profile, fixture: 'new_format_valid');
        $sync->execute($profile, fixture: 'new_format_valid');

        $this->assertSame(1, Profile::where('account_id', $profile->account_id)->where('handle', $profile->handle)->count());
        $this->assertSame(121000, $profile->fresh()->likes);
        $this->assertSame(11, $profile->fresh()->revision);
    }

    public function test_older_revision_arriving_last_does_not_overwrite_newer_accepted_data(): void
    {
        $profile = $this->seedProfile(likes: null, revision: null);

        /** @var SyncProfileAction $sync */
        $sync = $this->app->make(SyncProfileAction::class);

        // Newer revision 11 arrives first.
        $newer = $sync->execute($profile, fixture: 'new_format_valid');
        $profile->refresh();
        $this->assertSame('succeeded', $newer->status);
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);

        // Older revision 10 arrives late.
        $stale = $sync->execute($profile, fixture: 'old_format_valid');
        $profile->refresh();

        $this->assertSame('stale', $stale->status);
        $this->assertSame('stale_revision', $stale->error_code);
        $this->assertSame(121000, $profile->likes);
        $this->assertSame(11, $profile->revision);
    }

    public function test_refresh_cadence_boundaries_24h_above_100k_and_72h_at_or_below_100k(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00'));

        try {
            /** @var SyncProfileAction $sync */
            $sync = $this->app->make(SyncProfileAction::class);

            $cases = [
                100001 => 24,
                100000 => 72,
                99999 => 72,
            ];

            foreach ($cases as $likes => $expectedHours) {
                $profile = $this->seedProfile(handle: 'cadence_'.$likes, likes: null, revision: null);
                $source = $this->inlineSource(new UpstreamResponse(
                    statusCode: 200,
                    headers: [],
                    rawBody: json_encode(['likes' => $likes, 'revision' => 1], JSON_THROW_ON_ERROR),
                    json: ['likes' => $likes, 'revision' => 1],
                ));

                $sync->execute($profile, sourceOverride: $source);
                $profile->refresh();

                $this->assertTrue(
                    $profile->next_refresh_at?->equalTo(now()->addHours($expectedHours)),
                    "Expected {$expectedHours}h cadence for likes={$likes}, got {$profile->next_refresh_at}"
                );
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_scheduler_deduplicates_already_pending_refresh_work(): void
    {
        Queue::fake();

        $dueProfile = $this->seedProfile(handle: 'due_creator', likes: 120000, revision: 10);
        $dueProfile->forceFill(['next_refresh_at' => now()->subMinute(), 'refresh_queued_at' => null])->save();

        $futureProfile = $this->seedProfile(handle: 'future_creator', likes: 50000, revision: 10);
        $futureProfile->forceFill(['next_refresh_at' => now()->addHours(10), 'refresh_queued_at' => null])->save();

        /** @var ScheduleProfileRefreshAction $scheduler */
        $scheduler = $this->app->make(ScheduleProfileRefreshAction::class);

        $firstCount = $scheduler->execute();
        $secondCount = $scheduler->execute();

        $this->assertSame(1, $firstCount);
        $this->assertSame(0, $secondCount);
        $this->assertNotNull($dueProfile->fresh()->refresh_queued_at);
        Queue::assertPushed(RefreshProfileJob::class, 1);
    }

    private function seedProfile(
        string $handle = 'madison420ivy',
        ?int $likes = 120000,
        ?int $revision = 10,
        ?Carbon $lastSucceededAt = null,
    ): Profile {
        $account = Account::firstOrCreate(
            ['slug' => 'account-alpha'],
            ['name' => 'Account Alpha']
        );

        return Profile::create([
            'account_id' => $account->id,
            'handle' => $handle,
            'display_name' => 'Madison Ivy',
            'likes' => $likes,
            'revision' => $revision,
            'last_succeeded_at' => $lastSucceededAt,
        ]);
    }

    private function inlineSource(UpstreamResponse $response): ProfileSource
    {
        return new class($response) implements ProfileSource
        {
            public function __construct(private readonly UpstreamResponse $response) {}

            public function fetch(string $accountSlug, string $handle, ?string $fixture = null): UpstreamResponse
            {
                return $this->response;
            }
        };
    }
}
