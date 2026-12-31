<?php

namespace App\Console\Commands;

use App\Models\Scenery;
use App\Sceneries\AddonState;
use App\Sceneries\AirportMatcher;
use App\Sceneries\ProviderUnavailable;
use App\Sceneries\SceneryProviders;
use App\Sceneries\SceneryStore;
use App\Sceneries\SyncsCatalogue;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;

class FetchSceneryUpdates extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'fetch:scenery-updates
        {--days=2 : Fetch addons released or updated within this many days. 3650 is a full resync}
        {--recheck=200 : Max stored addons checked for removal per provider}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch new and updated sceneries from every provider with a catalogue, and remove those no longer there';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $providers = array_filter(SceneryProviders::enabled(), fn ($provider) => $provider instanceof SyncsCatalogue);
        if (empty($providers)) {
            $this->warn('No provider with a catalogue has its key set, skipping');
        }

        $complete = true;
        foreach ($providers as $provider) {
            $complete = $this->update($provider) && $complete;
        }

        return $complete ? Command::SUCCESS : Command::FAILURE;
    }

    private function update(SyncsCatalogue $provider): bool
    {
        $store = new SceneryStore($provider);
        $complete = true;
        $fetched = 0;

        $this->info('> Fetching updates from ' . $provider->source() . '...');
        try {
            $airportIndex = null;
            foreach ($provider->updatedSince(max(1, (int) $this->option('days'))) as $page) {
                $store->sync($page->items, airportIndex: $airportIndex ??= AirportMatcher::index());
                $fetched += count($page->items);
            }
        } catch (ProviderUnavailable $e) {
            $this->warn('Not every page could be fetched: ' . $e->getMessage());
            $complete = false;
        } catch (LockTimeoutException) {
            $this->warn('Another sync is writing, the rest is not stored');
            $complete = false;
        }
        unset($airportIndex);

        foreach ($store->unresolved as $reference => $title) {
            $this->line("  Unresolved: #$reference $title", verbosity: 'v');
        }

        $this->info('> Rechecking stored sceneries...');
        $checked = $this->recheck($provider, $store);

        $this->info("> Done, $fetched fetched: " . collect($store->stats + ['unresolved' => count($store->unresolved)] + $checked)->map(fn ($count, $key) => "$key=$count")->implode(', '));

        return $complete;
    }

    /**
     * Ask about the addons unseen for longest. Only the provider's explicit answer removes one, never an error.
     */
    private function recheck(SyncsCatalogue $provider, SceneryStore $store): array
    {
        $states = array_fill_keys(array_column(AddonState::cases(), 'value'), 0);
        $rowsByReference = $store->loadRows();
        $oldest = $rowsByReference->map(fn ($rows) => (string) $rows->max('source_checked_at'))->sort()
            ->filter(fn ($checkedAt) => $checkedAt < now()->subDay()->toDateTimeString())
            ->take(max(0, (int) $this->option('recheck')));

        $failures = 0;
        foreach ($oldest->keys() as $reference) {
            $state = $provider->state((string) $reference);
            $states[$state->value]++;
            $failures = $state === AddonState::Unknown ? $failures + 1 : 0;

            $ids = $rowsByReference[$reference]->pluck('id');
            if ($state === AddonState::Limited) {
                break;
            } elseif (in_array($state, [AddonState::Gone, AddonState::Paid, AddonState::Excluded])) {
                // Scenery bundled with the simulator (-1) doesn't depend on a store
                Scenery::whereIn('id', $ids)->where('payware', '!=', -1)->delete();
            }
            // An unclear answer counts as checked too, or a few broken ids would block the queue for good
            Scenery::query()->toBase()->whereIn('id', $ids)->update(['source_checked_at' => now()]);

            if ($failures >= 5) {
                $this->warn('The provider keeps failing, stopping the recheck for this run');
                break;
            }
        }

        return collect($states)->mapWithKeys(fn ($count, $state) => ["checked_$state" => $count])->all();
    }
}
