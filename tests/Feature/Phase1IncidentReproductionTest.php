<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\LegacyBrokenSyncProfileAction;
use App\Actions\SummarizeWorkloadAction;
use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class Phase1IncidentReproductionTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_handler_corrupts_120000_likes_to_zero_on_new_format_payload(): void
    {
        $profile = $this->seedMadisonProfile();

        /** @var LegacyBrokenSyncProfileAction $legacy */
        $legacy = $this->app->make(LegacyBrokenSyncProfileAction::class);

        $attempt = $legacy->execute(
            profile: $profile,
            fixture: 'new_format_valid',
            rateLimitStallMicros: 0,
        );

        $profile->refresh();

        // Reproduces the exact bug: nested profile.likes (121000) is missed and defaulted to 0.
        $this->assertSame(0, $profile->likes);
        $this->assertSame(11, $profile->revision);
        $this->assertNotNull($profile->last_succeeded_at);
        $this->assertNull($profile->last_failed_at);
        $this->assertSame('succeeded', $attempt->status);
    }

    public function test_legacy_handler_corrupts_data_and_marks_success_on_429_and_500(): void
    {
        /** @var LegacyBrokenSyncProfileAction $legacy */
        $legacy = $this->app->make(LegacyBrokenSyncProfileAction::class);

        foreach (['http_429_no_retry_after' => 429, 'http_500_empty_body' => 500] as $fixture => $expectedStatus) {
            $profile = $this->seedMadisonProfile(handle: 'creator_'.$expectedStatus);

            $attempt = $legacy->execute(
                profile: $profile,
                fixture: $fixture,
                rateLimitStallMicros: 0,
            );

            $profile->refresh();

            // Reproduces the exact bug: 429 and empty-body 500 wipe likes to 0 and still claim success.
            $this->assertSame(0, $profile->likes);
            $this->assertNotNull($profile->last_succeeded_at);
            $this->assertSame('succeeded', $attempt->status);
            $this->assertSame($expectedStatus, $attempt->http_status);
        }
    }

    public function test_incident_workload_dispatches_two_accounts_and_summarizes_legacy_corruption(): void
    {
        Queue::fake();

        $this->artisan('fansapi:workload', [
            '--scenario' => 'incident',
            '--mode' => 'legacy',
        ])->assertSuccessful();

        Queue::assertPushed(RefreshProfileJob::class, 16);

        $this->assertDatabaseHas('accounts', ['slug' => 'account-burst']);
        $this->assertDatabaseHas('accounts', ['slug' => 'account-healthy']);

        // Execute two representative jobs directly to verify SummarizeWorkloadAction output.
        $burstProfile = Profile::where('handle', 'madison420ivy')->firstOrFail();
        $healthyProfile = Profile::where('handle', 'healthy_creator_1')->firstOrFail();

        /** @var LegacyBrokenSyncProfileAction $legacy */
        $legacy = $this->app->make(LegacyBrokenSyncProfileAction::class);
        $legacy->execute($burstProfile, 'http_429_no_retry_after', rateLimitStallMicros: 0);
        $legacy->execute($healthyProfile, 'old_format_valid', rateLimitStallMicros: 0);

        /** @var SummarizeWorkloadAction $summaryAction */
        $summaryAction = $this->app->make(SummarizeWorkloadAction::class);
        $summary = $summaryAction->execute('legacy');

        $this->assertSame(2, $summary['total_attempts']);
        $this->assertSame(2, $summary['claimed_successes']);
        $this->assertSame(1, $summary['valid_refreshes']);
        $this->assertSame(2.0, $summary['attempts_per_successful_refresh']);
        $this->assertSame(0, $burstProfile->fresh()->likes);
        $this->assertSame(120000, $healthyProfile->fresh()->likes);
    }

    private function seedMadisonProfile(string $handle = 'madison420ivy'): Profile
    {
        $account = Account::firstOrCreate(
            ['slug' => 'account-burst'],
            ['name' => 'Account Burst']
        );

        return Profile::create([
            'account_id' => $account->id,
            'handle' => $handle,
            'display_name' => 'Madison Ivy',
            'likes' => 120000,
            'revision' => 10,
        ]);
    }
}
