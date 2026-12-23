<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Console\Command;

class RunProfileWorkloadCommand extends Command
{
    protected $signature = 'fansapi:workload
        {--mode=fixed : Execution mode (legacy or fixed)}
        {--fixture=old_format_valid : Upstream fixture name}
        {--count=1 : Number of jobs to dispatch per profile}';

    protected $description = 'Dispatch a repeatable profile refresh workload to Redis/Horizon';

    public function handle(): int
    {
        $mode = (string) $this->option('mode');
        $fixture = (string) $this->option('fixture');
        $count = max(1, (int) $this->option('count'));

        if (! in_array($mode, ['legacy', 'fixed'], true)) {
            $this->error("Invalid mode [{$mode}]. Expected 'legacy' or 'fixed'.");

            return self::FAILURE;
        }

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
}
