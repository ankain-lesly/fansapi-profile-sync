<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\SyncProfileAction;
use App\Clients\LocalFixtureProfileSource;
use App\Clients\OnlyFansHttpProfileSource;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Console\Command;

class FetchProfileCommand extends Command
{
    protected $signature = 'fansapi:fetch
        {handle=madison420ivy : OnlyFans profile handle to fetch}
        {--account=account-alpha : Account slug}
        {--source=http : Profile source (http or fixture)}
        {--fixture=new_format_valid : Fixture name when using --source=fixture}';

    protected $description = 'Fetch and sync a single profile with peak RAM delta reporting';

    public function handle(
        SyncProfileAction $syncAction,
        OnlyFansHttpProfileSource $httpSource,
        LocalFixtureProfileSource $fixtureSource,
    ): int {
        $handle = (string) $this->argument('handle');
        $accountSlug = (string) $this->option('account');
        $sourceType = (string) $this->option('source');
        $fixture = $sourceType === 'fixture' ? (string) $this->option('fixture') : null;

        if (! in_array($sourceType, ['http', 'fixture'], true)) {
            $this->error("Invalid source [{$sourceType}]. Expected 'http' or 'fixture'.");

            return self::FAILURE;
        }

        $account = Account::firstOrCreate(
            ['slug' => $accountSlug],
            ['name' => ucfirst(str_replace('-', ' ', $accountSlug))]
        );

        $profile = Profile::firstOrCreate(
            ['account_id' => $account->id, 'handle' => $handle],
            ['display_name' => $handle]
        );

        $memBefore = memory_get_usage(true);

        $attempt = $syncAction->execute(
            profile: $profile,
            fixture: $fixture,
            sourceOverride: $sourceType === 'http' ? $httpSource : $fixtureSource,
        );

        $memDeltaKb = round((memory_get_usage(true) - $memBefore) / 1024, 2);
        $peakMb = round(memory_get_peak_usage(true) / (1024 * 1024), 2);
        $profile->refresh();

        $this->table(
            ['Field', 'Value'],
            [
                ['Handle', $profile->handle],
                ['Source', $sourceType],
                ['Outcome', $attempt->status],
                ['HTTP Status', (string) ($attempt->http_status ?? 'n/a')],
                ['Error Code', $attempt->error_code ?? 'none'],
                ['Stored Likes', $profile->likes !== null ? (string) $profile->likes : 'null'],
                ['Stored Revision', $profile->revision !== null ? (string) $profile->revision : 'null'],
                ['Next Refresh At', $profile->next_refresh_at?->toIso8601String() ?? 'null'],
                ['RAM Delta (KB)', (string) $memDeltaKb],
                ['Peak RAM (MB)', (string) $peakMb],
            ]
        );

        return self::SUCCESS;
    }
}
