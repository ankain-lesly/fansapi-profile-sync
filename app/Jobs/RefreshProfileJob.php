<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\LegacyBrokenSyncProfileAction;
use App\Actions\SyncProfileAction;
use App\Models\Profile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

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
        public readonly int $legacyRateLimitStallMicros = 400_000,
    ) {}

    public function handle(
        SyncProfileAction $syncAction,
        LegacyBrokenSyncProfileAction $legacyAction,
    ): void {
        $profile = Profile::with('account')->find($this->profileId);
        if ($profile === null || $profile->account === null) {
            return;
        }

        $attemptNumber = $this->attempts();
        $jobUuid = $this->job?->uuid();

        if ($this->mode === 'legacy') {
            $legacyAction->execute(
                profile: $profile,
                fixture: $this->fixture,
                jobUuid: $jobUuid,
                attemptNumber: $attemptNumber,
                enqueuedAt: $this->enqueuedAt,
                rateLimitStallMicros: $this->legacyRateLimitStallMicros,
            );

            return;
        }

        $syncAction->execute(
            profile: $profile,
            fixture: $this->fixture,
            jobUuid: $jobUuid,
            attemptNumber: $attemptNumber,
            enqueuedAt: $this->enqueuedAt,
        );
    }
}
