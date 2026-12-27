<?php

namespace App\Console\Commands;

use App\Helpers\FlightsimApiHelper;
use App\Helpers\FlightsimSceneryStore;
use App\Helpers\SceneryHelper;
use App\Models\Scenery;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Sleep;

class FetchSceneryUpdates extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'fetch:scenery-updates
        {--days=2 : Fetch addons released or updated within this many days}
        {--recheck=200 : Max stored addons checked for removal per run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch new and updated free airport sceneries from the flightsim.to API, and remove those gone or now paid';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! FlightsimApiHelper::enabled()) {
            $this->warn('APP_FSTO_KEY is not set, skipping');

            return Command::SUCCESS;
        }

        $store = new FlightsimSceneryStore;
        if (! $store->ready()) {
            $this->error('MSFS2020/MSFS2024 simulators are missing');

            return Command::FAILURE;
        }

        $this->info('> Fetching updated sceneries...');
        $search = FlightsimApiHelper::searchPages(['updated' => max(1, (int) $this->option('days')), 'sort' => 'updated'], wait: true, timeout: 20);
        $complete = $search['complete'];
        if (! $complete) {
            $this->warn('Not every page could be fetched');
        }

        try {
            $store->storeFromApi($search['addons'], airportIndex: empty($search['addons']) ? [] : SceneryHelper::airportIndex());
        } catch (LockTimeoutException) {
            $this->warn('Another sync is writing, nothing stored');
            $complete = false;
        }
        foreach ($store->unresolved as $addonId => $title) {
            $this->line("  Unresolved: #$addonId $title", verbosity: 'v');
        }

        $this->info('> Rechecking stored sceneries...');
        $checked = $this->recheck($store);

        $this->info('> Done, ' . count($search['addons']) . ' fetched: ' . collect($store->stats + $checked)->map(fn ($count, $key) => "$key=$count")->implode(', '));

        return $complete ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Ask the API about the addons unseen for longest. Only its explicit answer removes one, never an error.
     */
    private function recheck(FlightsimSceneryStore $store): array
    {
        $states = ['free' => 0, 'paid' => 0, 'gone' => 0, 'unknown' => 0, 'limited' => 0];
        $rowsByAddon = $store->loadRows();
        $oldest = $rowsByAddon->map(fn ($rows) => (string) $rows->max('source_checked_at'))->sort()
            ->filter(fn ($checkedAt) => $checkedAt < now()->subDay()->toDateTimeString())
            ->take(max(0, (int) $this->option('recheck')));

        $failures = 0;
        foreach ($oldest->keys() as $addonId) {
            $state = FlightsimApiHelper::addonState($addonId);
            $states[$state]++;
            $failures = $state === 'unknown' ? $failures + 1 : 0;

            $ids = $rowsByAddon[$addonId]->pluck('id');
            if ($state === 'limited') {
                break;
            } elseif ($state === 'gone') {
                Scenery::whereIn('id', $ids)->delete();
            } elseif ($state === 'paid') {
                $store->removePaid($rowsByAddon[$addonId]);
            }
            // An unclear answer counts as checked too, or a few broken ids would block the queue for good
            Scenery::query()->toBase()->whereIn('id', $ids)->update(['source_checked_at' => now()]);

            if ($failures >= 5) {
                $this->warn('The API keeps failing, stopping the recheck for this run');
                break;
            }

            // The lookup allows 120 a minute
            Sleep::for(550)->milliseconds();
        }

        return collect($states)->mapWithKeys(fn ($count, $state) => ["checked_$state" => $count])->all();
    }
}
