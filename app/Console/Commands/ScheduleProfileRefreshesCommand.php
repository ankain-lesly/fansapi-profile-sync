<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ScheduleProfileRefreshAction;
use Illuminate\Console\Command;

class ScheduleProfileRefreshesCommand extends Command
{
    protected $signature = 'fansapi:schedule-refreshes {--fixture= : Optional fixture name for scheduled jobs}';

    protected $description = 'Enqueue due profile refresh jobs without duplicating pending work';

    public function handle(ScheduleProfileRefreshAction $scheduleAction): int
    {
        $fixture = $this->option('fixture');
        $count = $scheduleAction->execute(
            fixture: is_string($fixture) && $fixture !== '' ? $fixture : null,
        );

        $this->info("Scheduled {$count} due profile refresh job(s).");

        return self::SUCCESS;
    }
}
