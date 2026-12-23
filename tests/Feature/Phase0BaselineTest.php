<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Clients\ProfileSource;
use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class Phase0BaselineTest extends TestCase
{
    use RefreshDatabase;

    public function test_profiles_enforce_unique_account_and_handle_and_support_scout_search(): void
    {
        $account = Account::create([
            'slug' => 'account-alpha',
            'name' => 'Account Alpha',
        ]);

        $profile = Profile::create([
            'account_id' => $account->id,
            'handle' => 'madison420ivy',
            'display_name' => 'Madison Ivy',
            'likes' => 120000,
            'revision' => 10,
        ]);

        $results = Profile::search('madison420ivy')->get();
        $this->assertCount(1, $results);
        $this->assertSame($profile->id, $results->first()?->id);

        $this->expectException(QueryException::class);

        Profile::create([
            'account_id' => $account->id,
            'handle' => 'madison420ivy',
            'likes' => 120000,
            'revision' => 10,
        ]);
    }

    public function test_all_eight_deterministic_upstream_fixtures_load_as_expected(): void
    {
        /** @var ProfileSource $source */
        $source = $this->app->make(ProfileSource::class);

        $old = $source->fetch('account-alpha', 'madison420ivy', 'old_format_valid');
        $this->assertSame(200, $old->statusCode);
        $this->assertSame(120000, $old->json['likes'] ?? null);
        $this->assertSame(10, $old->json['revision'] ?? null);

        $new = $source->fetch('account-alpha', 'madison420ivy', 'new_format_valid');
        $this->assertSame(200, $new->statusCode);
        $this->assertSame(121000, $new->json['profile']['likes'] ?? null);
        $this->assertSame(11, $new->json['revision'] ?? null);

        $rateLimited = $source->fetch('account-alpha', 'madison420ivy', 'http_429_no_retry_after');
        $this->assertSame(429, $rateLimited->statusCode);
        $this->assertArrayNotHasKey('Retry-After', $rateLimited->headers);

        $serverError = $source->fetch('account-alpha', 'madison420ivy', 'http_500_empty_body');
        $this->assertSame(500, $serverError->statusCode);
        $this->assertSame('', $serverError->rawBody);
        $this->assertNull($serverError->json);

        $zero = $source->fetch('account-alpha', 'madison420ivy', 'likes_zero');
        $this->assertSame(200, $zero->statusCode);
        $this->assertSame(0, $zero->json['likes'] ?? null);

        $missing = $source->fetch('account-alpha', 'madison420ivy', 'likes_missing');
        $this->assertSame(200, $missing->statusCode);
        $this->assertArrayNotHasKey('likes', $missing->json ?? []);

        $negative = $source->fetch('account-alpha', 'madison420ivy', 'likes_negative');
        $this->assertSame(200, $negative->statusCode);
        $this->assertSame(-5, $negative->json['likes'] ?? null);

        $nonNumeric = $source->fetch('account-alpha', 'madison420ivy', 'likes_non_numeric');
        $this->assertSame(200, $nonNumeric->statusCode);
        $this->assertSame('120k', $nonNumeric->json['likes'] ?? null);
    }

    public function test_workload_command_dispatches_refresh_profile_jobs(): void
    {
        Queue::fake();

        $this->artisan('fansapi:workload', [
            '--mode' => 'fixed',
            '--fixture' => 'old_format_valid',
            '--count' => 2,
        ])->assertSuccessful();

        Queue::assertPushed(RefreshProfileJob::class, 2);
    }

    public function test_timeout_alignment_invariant_holds_in_config(): void
    {
        $jobTimeout = (new RefreshProfileJob(1))->timeout;
        $workerTimeout = (int) config('horizon.defaults.supervisor-1.timeout');
        $redisRetryAfter = (int) config('queue.connections.redis.retry_after');

        $this->assertLessThan($workerTimeout, $jobTimeout);
        $this->assertLessThan($redisRetryAfter, $workerTimeout);
    }
}
