<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Clients\ProfileSource;
use App\Models\Profile;
use App\Models\SyncAttempt;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public int $tries = 1;

    public function __construct(
        public readonly int $profileId,
        public readonly string $mode = 'fixed',
        public readonly ?string $fixture = null,
        public readonly ?string $enqueuedAt = null,
    ) {}

    public function handle(ProfileSource $source): void
    {
        $profile = Profile::with('account')->find($this->profileId);
        if ($profile === null || $profile->account === null) {
            return;
        }

        $startedAt = now();
        $attemptNumber = $this->attempts();
        $jobUuid = $this->job?->uuid();

        $response = $source->fetch(
            accountSlug: $profile->account->slug,
            handle: $profile->handle,
            fixture: $this->fixture,
        );

        SyncAttempt::create([
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'mode' => $this->mode,
            'job_uuid' => $jobUuid,
            'attempt_number' => $attemptNumber,
            'status' => $response->statusCode === 200 ? 'succeeded' : 'failed',
            'http_status' => $response->statusCode,
            'error_code' => $response->statusCode === 200 ? null : 'http_'.$response->statusCode,
            'enqueued_at' => $this->enqueuedAt !== null ? Carbon::parse($this->enqueuedAt) : null,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ]);

        Log::info('profile.refresh.baseline_executed', [
            'account' => $profile->account->slug,
            'profile' => $profile->handle,
            'job_id' => $jobUuid,
            'attempt' => $attemptNumber,
            'mode' => $this->mode,
            'http_status' => $response->statusCode,
        ]);
    }
}
