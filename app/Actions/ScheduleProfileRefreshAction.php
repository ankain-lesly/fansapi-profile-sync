<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Support\Carbon;

final class ScheduleProfileRefreshAction
{
    public function execute(?Carbon $now = null, ?string $fixture = null): int
    {
        $now ??= now();

        $dueIds = Profile::query()
            ->whereNull('refresh_queued_at')
            ->where(static function ($query) use ($now): void {
                $query->whereNull('next_refresh_at')
                    ->orWhere('next_refresh_at', '<=', $now);
            })
            ->pluck('id');

        $queuedCount = 0;
        $enqueuedAt = $now->toIso8601String();

        foreach ($dueIds as $profileId) {
            // Atomic claim prevents concurrent/repeated scheduler ticks from enqueuing duplicate pending jobs.
            $claimed = Profile::whereKey($profileId)
                ->whereNull('refresh_queued_at')
                ->update(['refresh_queued_at' => $now]);

            if ($claimed === 1) {
                RefreshProfileJob::dispatch(
                    profileId: (int) $profileId,
                    mode: 'fixed',
                    fixture: $fixture,
                    enqueuedAt: $enqueuedAt,
                );
                $queuedCount++;
            }
        }

        return $queuedCount;
    }
}
