<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\SummarizeWorkloadAction;
use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Models\SyncAttempt;
use Illuminate\Console\Command;

class RunProfileWorkloadCommand extends Command
{
    protected $signature = 'fansapi:workload
        {--mode=fixed : Execution mode (legacy or fixed)}
        {--scenario=single : Workload scenario (single or incident)}
        {--fixture=old_format_valid : Upstream fixture name for single scenario}
        {--count=1 : Number of jobs to dispatch in single scenario}
        {--report : Display workload metrics report for the selected mode instead of dispatching}
        {--compare : Display side-by-side Before (legacy) vs After (fixed) workload comparison}
        {--fresh : Clear prior sync attempts for the selected mode before dispatching}';

    protected $description = 'Dispatch a repeatable profile refresh workload or report before/after metrics';

    public function handle(SummarizeWorkloadAction $summarizeWorkload): int
    {
        if ((bool) $this->option('compare')) {
            return $this->renderComparison($summarizeWorkload);
        }

        $mode = (string) $this->option('mode');
        $scenario = (string) $this->option('scenario');

        if (! in_array($mode, ['legacy', 'fixed'], true)) {
            $this->error("Invalid mode [{$mode}]. Expected 'legacy' or 'fixed'.");

            return self::FAILURE;
        }

        if ((bool) $this->option('report')) {
            return $this->renderReport($summarizeWorkload, $mode);
        }

        if ((bool) $this->option('fresh')) {
            SyncAttempt::where('mode', $mode)->delete();
        }

        if ($scenario === 'incident') {
            return $this->dispatchIncidentScenario($mode);
        }

        if ($scenario !== 'single') {
            $this->error("Invalid scenario [{$scenario}]. Expected 'single' or 'incident'.");

            return self::FAILURE;
        }

        $fixture = (string) $this->option('fixture');
        $count = max(1, (int) $this->option('count'));

        $account = Account::firstOrCreate(
            ['slug' => 'account-alpha'],
            ['name' => 'Account Alpha']
        );

        $profile = Profile::firstOrCreate(
            [
                'account_id' => $account->id,
                'handle' => 'madison420ivy',
            ],
            [
                'display_name' => 'Madison Ivy',
                'likes' => 120000,
                'revision' => 10,
            ]
        );

        $enqueuedAt = now()->toIso8601String();

        for ($i = 0; $i < $count; $i++) {
            RefreshProfileJob::dispatch(
                profileId: $profile->id,
                mode: $mode,
                fixture: $fixture,
                enqueuedAt: $enqueuedAt,
            );
        }

        $this->info("Dispatched {$count} job(s) for {$account->slug}/{$profile->handle} [mode={$mode}, fixture={$fixture}].");

        return self::SUCCESS;
    }

    private function dispatchIncidentScenario(string $mode): int
    {
        $burstAccount = Account::firstOrCreate(
            ['slug' => 'account-burst'],
            ['name' => 'Account Burst (Rate Limited)']
        );

        $healthyAccount = Account::firstOrCreate(
            ['slug' => 'account-healthy'],
            ['name' => 'Account Healthy']
        );

        $burstProfile = Profile::updateOrCreate(
            ['account_id' => $burstAccount->id, 'handle' => 'madison420ivy'],
            [
                'display_name' => 'Madison Ivy',
                'likes' => 120000,
                'revision' => 10,
                'last_attempted_at' => null,
                'last_succeeded_at' => now()->subDay(),
                'last_failed_at' => null,
                'last_error_code' => null,
                'last_error_message' => null,
            ]
        );

        $enqueuedAt = now()->toIso8601String();

        // Account A bursts 10x HTTP 429, 1x new_format_valid, 1x HTTP 500 empty body.
        $burstFixtures = [
            ...array_fill(0, 10, 'http_429_no_retry_after'),
            'new_format_valid',
            'http_500_empty_body',
        ];

        foreach ($burstFixtures as $fixture) {
            RefreshProfileJob::dispatch(
                profileId: $burstProfile->id,
                mode: $mode,
                fixture: $fixture,
                enqueuedAt: $enqueuedAt,
            );
        }

        // Account B queues 4 distinct healthy profiles behind the burst.
        for ($i = 1; $i <= 4; $i++) {
            $healthyProfile = Profile::updateOrCreate(
                ['account_id' => $healthyAccount->id, 'handle' => "healthy_creator_{$i}"],
                [
                    'display_name' => "Healthy Creator {$i}",
                    'likes' => 120000,
                    'revision' => 10,
                    'last_attempted_at' => null,
                    'last_succeeded_at' => now()->subDay(),
                    'last_failed_at' => null,
                    'last_error_code' => null,
                    'last_error_message' => null,
                    'refresh_queued_at' => null,
                ]
            );

            RefreshProfileJob::dispatch(
                profileId: $healthyProfile->id,
                mode: $mode,
                fixture: 'old_format_valid',
                enqueuedAt: $enqueuedAt,
            );
        }

        $this->info("Dispatched incident workload [mode={$mode}]: 12 burst jobs (account-burst) + 4 healthy jobs (account-healthy).");

        return self::SUCCESS;
    }

    private function renderReport(SummarizeWorkloadAction $summarizeWorkload, string $mode): int
    {
        $summary = $summarizeWorkload->execute($mode);

        $this->info("=== Workload Report [mode={$summary['mode']}] ===");
        $this->table(
            ['Metric', 'Value'],
            [
                ['Total Attempts', (string) $summary['total_attempts']],
                ['Claimed Successes (Completed Jobs)', (string) $summary['claimed_successes']],
                ['Valid Refreshes (HTTP 200)', (string) $summary['valid_refreshes']],
                ['Retried Attempts', (string) $summary['retried_attempts']],
                ['Failed Attempts', (string) $summary['failed_attempts']],
                ['Attempts / Valid Refresh', $summary['attempts_per_successful_refresh'] !== null ? (string) $summary['attempts_per_successful_refresh'] : 'n/a'],
                ['Oldest Waiting Job Age (ms)', (string) $summary['oldest_waiting_job_age_ms']],
            ]
        );

        if ($summary['per_account'] !== []) {
            $rows = [];
            foreach ($summary['per_account'] as $slug => $stats) {
                $rows[] = [
                    $slug,
                    (string) $stats['attempts'],
                    (string) $stats['claimed_successes'],
                    (string) $stats['valid_refreshes'],
                    (string) $stats['retried'],
                    (string) $stats['failed'],
                    (string) $stats['oldest_waiting_job_age_ms'],
                ];
            }

            $this->table(
                ['Account', 'Attempts', 'Claimed Success', 'Valid Refreshes', 'Retried', 'Failed', 'Oldest Wait (ms)'],
                $rows
            );
        }

        if ($summary['profiles'] !== []) {
            $profileRows = array_map(
                static fn (array $p): array => [
                    $p['account'],
                    $p['handle'],
                    $p['likes'] !== null ? (string) $p['likes'] : 'null',
                    $p['revision'] !== null ? (string) $p['revision'] : 'null',
                    $p['last_succeeded_at'] ?? 'null',
                    $p['last_failed_at'] ?? 'null',
                ],
                $summary['profiles']
            );

            $this->table(
                ['Account', 'Handle', 'Stored Likes', 'Revision', 'Last Succeeded', 'Last Failed'],
                $profileRows
            );
        }

        return self::SUCCESS;
    }

    private function renderComparison(SummarizeWorkloadAction $summarizeWorkload): int
    {
        $before = $summarizeWorkload->execute('legacy');
        $after = $summarizeWorkload->execute('fixed');

        $beforeHealthyWait = $before['per_account']['account-healthy']['oldest_waiting_job_age_ms'] ?? 0;
        $afterHealthyWait = $after['per_account']['account-healthy']['oldest_waiting_job_age_ms'] ?? 0;

        $this->info('=== Before (legacy) vs After (fixed) Workload Comparison ===');
        $this->table(
            ['Metric', 'Before (legacy)', 'After (fixed)'],
            [
                ['Total Attempts', (string) $before['total_attempts'], (string) $after['total_attempts']],
                ['Claimed Successes (Completed Jobs)', (string) $before['claimed_successes'], (string) $after['claimed_successes']],
                ['Valid Refreshes (HTTP 200)', (string) $before['valid_refreshes'], (string) $after['valid_refreshes']],
                ['False Successes (Claimed - Valid)', (string) max(0, $before['claimed_successes'] - $before['valid_refreshes']), (string) max(0, $after['claimed_successes'] - $after['valid_refreshes'])],
                ['Retried Attempts', (string) $before['retried_attempts'], (string) $after['retried_attempts']],
                ['Attempts / Valid Refresh', $before['attempts_per_successful_refresh'] !== null ? (string) $before['attempts_per_successful_refresh'] : 'n/a', $after['attempts_per_successful_refresh'] !== null ? (string) $after['attempts_per_successful_refresh'] : 'n/a'],
                ['Oldest Waiting Job Age — Overall (ms)', (string) $before['oldest_waiting_job_age_ms'], (string) $after['oldest_waiting_job_age_ms']],
                ['Oldest Waiting Job Age — Healthy Account (ms)', (string) $beforeHealthyWait, (string) $afterHealthyWait],
            ]
        );

        return self::SUCCESS;
    }
}
