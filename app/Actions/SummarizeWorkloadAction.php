<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Profile;
use App\Models\SyncAttempt;
use Illuminate\Support\Collection;

final class SummarizeWorkloadAction
{
    /**
     * @return array{
     *     mode: string,
     *     total_attempts: int,
     *     claimed_successes: int,
     *     valid_refreshes: int,
     *     retried_attempts: int,
     *     failed_attempts: int,
     *     attempts_per_successful_refresh: ?float,
     *     oldest_waiting_job_age_ms: int,
     *     per_account: array<string, array{attempts: int, claimed_successes: int, valid_refreshes: int, retried: int, failed: int, oldest_waiting_job_age_ms: int}>,
     *     profiles: list<array{account: string, handle: string, likes: ?int, revision: ?int, last_succeeded_at: ?string, last_failed_at: ?string, last_error_code: ?string}>
     * }
     */
    public function execute(string $mode): array
    {
        /** @var Collection<int, SyncAttempt> $attempts */
        $attempts = SyncAttempt::with(['account', 'profile'])
            ->where('mode', $mode)
            ->orderBy('id')
            ->get();

        $totalAttempts = $attempts->count();
        $claimedSuccesses = $attempts->where('status', 'succeeded')->count();
        $retriedAttempts = $attempts->where('status', 'retried')->count();
        $failedAttempts = $attempts->where('status', 'failed')->count();

        // A valid refresh requires HTTP 200 AND status=succeeded (not a 429/500 falsely marked succeeded).
        $validRefreshes = $attempts->filter(
            static fn (SyncAttempt $attempt): bool => $attempt->status === 'succeeded' && $attempt->http_status === 200
        )->count();

        $attemptsPerSuccess = $validRefreshes > 0
            ? round($totalAttempts / $validRefreshes, 2)
            : null;

        $oldestWaitingMs = $this->maxWaitMs($attempts);

        $perAccount = [];
        foreach ($attempts->groupBy(static fn (SyncAttempt $a): string => $a->account?->slug ?? 'unknown') as $slug => $group) {
            $perAccount[$slug] = [
                'attempts' => $group->count(),
                'claimed_successes' => $group->where('status', 'succeeded')->count(),
                'valid_refreshes' => $group->filter(
                    static fn (SyncAttempt $a): bool => $a->status === 'succeeded' && $a->http_status === 200
                )->count(),
                'retried' => $group->where('status', 'retried')->count(),
                'failed' => $group->where('status', 'failed')->count(),
                'oldest_waiting_job_age_ms' => $this->maxWaitMs($group),
            ];
        }

        $profiles = Profile::with('account')
            ->orderBy('id')
            ->get()
            ->map(static fn (Profile $p): array => [
                'account' => $p->account?->slug ?? 'unknown',
                'handle' => $p->handle,
                'likes' => $p->likes,
                'revision' => $p->revision,
                'last_succeeded_at' => $p->last_succeeded_at?->toIso8601String(),
                'last_failed_at' => $p->last_failed_at?->toIso8601String(),
                'last_error_code' => $p->last_error_code,
            ])
            ->values()
            ->all();

        return [
            'mode' => $mode,
            'total_attempts' => $totalAttempts,
            'claimed_successes' => $claimedSuccesses,
            'valid_refreshes' => $validRefreshes,
            'retried_attempts' => $retriedAttempts,
            'failed_attempts' => $failedAttempts,
            'attempts_per_successful_refresh' => $attemptsPerSuccess,
            'oldest_waiting_job_age_ms' => $oldestWaitingMs,
            'per_account' => $perAccount,
            'profiles' => $profiles,
        ];
    }

    /**
     * @param  Collection<int, SyncAttempt>  $attempts
     */
    private function maxWaitMs(Collection $attempts): int
    {
        $maxMs = 0;

        foreach ($attempts as $attempt) {
            if ($attempt->enqueued_at === null || $attempt->started_at === null) {
                continue;
            }

            $waitMs = (int) max(0, $attempt->enqueued_at->diffInMilliseconds($attempt->started_at, false));
            if ($waitMs > $maxMs) {
                $maxMs = $waitMs;
            }
        }

        return $maxMs;
    }
}
