<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class IsolateAccountRateLimits
{
    public static function cooldownKey(int $accountId): string
    {
        return "fansapi:account_cooldown:{$accountId}";
    }

    public static function slotKey(int $accountId): string
    {
        return "fansapi:account_slot:{$accountId}";
    }

    public function handle(object $job, Closure $next): void
    {
        if (! $job instanceof RefreshProfileJob || $job->mode !== 'fixed') {
            $next($job);

            return;
        }

        $accountId = Profile::whereKey($job->profileId)->value('account_id');
        if (! is_int($accountId) && ! is_numeric($accountId)) {
            $next($job);

            return;
        }

        $accountId = (int) $accountId;
        $minJitter = max(1, (int) config('fansapi.queue.jitter_min_seconds', 1));
        $maxJitter = max($minJitter, (int) config('fansapi.queue.jitter_max_seconds', 3));

        // 1. Account cooldown guard: release immediately without calling upstream or holding a worker.
        if (Cache::has(self::cooldownKey($accountId))) {
            $delay = random_int($minJitter, $maxJitter);

            Log::info('profile.refresh.account_cooldown_released', [
                'account_id' => $accountId,
                'profile_id' => $job->profileId,
                'job_id' => $job->job?->uuid(),
                'attempt' => $job->attempts(),
                'delay_seconds' => $delay,
            ]);

            $job->release($delay);

            return;
        }

        // 2. Per-account concurrency cap: at most one in-flight job per account so healthy accounts keep moving.
        $lockSeconds = max(5, (int) config('fansapi.queue.account_lock_seconds', 35));
        $lock = Cache::lock(self::slotKey($accountId), $lockSeconds);

        if (! $lock->get()) {
            $delay = random_int($minJitter, $maxJitter);
            $job->release($delay);

            return;
        }

        try {
            $next($job);
        } finally {
            $lock->release();
        }
    }
}
