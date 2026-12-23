<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\LegacyBrokenSyncProfileAction;
use App\Actions\SyncProfileAction;
use App\Jobs\Middleware\IsolateAccountRateLimits;
use App\Models\Profile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    /**
     * Aligned strictly below Horizon supervisor timeout (45s) and Redis retry_after (90s).
     */
    public int $timeout = 30;

    /**
     * Upper bound on total queue pops (including middleware releases); per-error retry caps
     * are enforced explicitly in handle().
     */
    public int $tries = 12;

    public int $maxExceptions = 3;

    public function __construct(
        public readonly int $profileId,
        public readonly string $mode = 'fixed',
        public readonly ?string $fixture = null,
        public readonly ?string $enqueuedAt = null,
        public readonly int $legacyRateLimitStallMicros = 400_000,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        if ($this->mode !== 'fixed') {
            return [];
        }

        return [
            new IsolateAccountRateLimits,
            (new WithoutOverlapping("profile:{$this->profileId}"))
                ->releaseAfter(2)
                ->expireAfter(45),
        ];
    }

    public function handle(
        SyncProfileAction $syncAction,
        LegacyBrokenSyncProfileAction $legacyAction,
    ): void {
        $profile = Profile::with('account')->find($this->profileId);
        if ($profile === null || $profile->account === null) {
            return;
        }

        $attemptNumber = max(1, $this->attempts());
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

        $attempt = $syncAction->execute(
            profile: $profile,
            fixture: $this->fixture,
            jobUuid: $jobUuid,
            attemptNumber: $attemptNumber,
            enqueuedAt: $this->enqueuedAt,
            clearPendingOnFailure: false,
        );

        if ($attempt->status !== 'failed') {
            return;
        }

        $errorCode = $attempt->error_code;

        // 1. HTTP 429 without Retry-After: set per-account cooldown + release with randomized jitter up to cap.
        if ($errorCode === 'http_429') {
            $cooldownSeconds = max(1, (int) config('fansapi.queue.account_cooldown_seconds', 2));
            Cache::put(
                IsolateAccountRateLimits::cooldownKey($profile->account_id),
                true,
                now()->addSeconds($cooldownSeconds),
            );

            $max429Retries = max(1, (int) config('fansapi.queue.max_429_retries', 3));
            if ($attemptNumber < $max429Retries) {
                $delay = $this->computeJitteredDelay($attemptNumber);
                $attempt->update(['status' => 'retried']);

                Log::info('profile.refresh.retry_scheduled', [
                    'account' => $profile->account->slug,
                    'profile' => $profile->handle,
                    'job_id' => $jobUuid,
                    'attempt' => $attemptNumber,
                    'error_code' => $errorCode,
                    'delay_seconds' => $delay,
                ]);

                $this->release($delay);

                return;
            }

            $this->finalizeExhaustedFailure($profile, $jobUuid, $attemptNumber, $errorCode);

            return;
        }

        // 2. Transient 5xx / timeout: bounded exponential backoff + jitter up to cap.
        if (in_array($errorCode, ['http_5xx', 'upstream_timeout'], true)) {
            $maxTransientRetries = max(1, (int) config('fansapi.queue.max_transient_retries', 3));
            if ($attemptNumber < $maxTransientRetries) {
                $delay = $this->computeJitteredDelay($attemptNumber);
                $attempt->update(['status' => 'retried']);

                Log::info('profile.refresh.retry_scheduled', [
                    'account' => $profile->account->slug,
                    'profile' => $profile->handle,
                    'job_id' => $jobUuid,
                    'attempt' => $attemptNumber,
                    'error_code' => $errorCode,
                    'delay_seconds' => $delay,
                ]);

                $this->release($delay);

                return;
            }

            $this->finalizeExhaustedFailure($profile, $jobUuid, $attemptNumber, $errorCode);

            return;
        }

        // 3. Permanent 4xx / malformed payload: fail fast without blind retries, preserving valid stored data.
        Profile::whereKey($profile->id)->update(['refresh_queued_at' => null]);

        Log::warning('profile.refresh.permanent_failure', [
            'account' => $profile->account->slug,
            'profile' => $profile->handle,
            'job_id' => $jobUuid,
            'attempt' => $attemptNumber,
            'error_code' => $errorCode,
        ]);
    }

    private function computeJitteredDelay(int $attemptNumber): int
    {
        $minJitter = max(1, (int) config('fansapi.queue.jitter_min_seconds', 1));
        $maxJitter = max($minJitter, (int) config('fansapi.queue.jitter_max_seconds', 3));
        $base = min(8, 1 << max(0, $attemptNumber - 1));

        return $base + random_int($minJitter, $maxJitter);
    }

    private function finalizeExhaustedFailure(
        Profile $profile,
        ?string $jobUuid,
        int $attemptNumber,
        string $errorCode,
    ): void {
        Profile::whereKey($profile->id)->update(['refresh_queued_at' => null]);

        Log::warning('profile.refresh.retry_exhausted', [
            'account' => $profile->account->slug,
            'profile' => $profile->handle,
            'job_id' => $jobUuid,
            'attempt' => $attemptNumber,
            'error_code' => $errorCode,
        ]);
    }
}
