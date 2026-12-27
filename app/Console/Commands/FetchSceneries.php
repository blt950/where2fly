<?php

namespace App\Console\Commands;

use App\Helpers\FlightsimSceneryStore;
use App\Helpers\SceneryHelper;
use App\Models\Scenery;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

class FetchSceneries extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'fetch:sceneries {--probe-limit=50 : Max addon pages checked for deletion per run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Full resync of free MSFS airport sceneries from the flightsim.to map feeds, run by hand';

    public const FEED_URL = 'https://flightsim.to/map-data/new/output';

    public const ADDON_URL = 'https://flightsim.to/addon/';

    // Intl, Regional, GA, Mountain, Small island, Bush strip, Remote airstrip and Military airports
    public const CATEGORIES = [3, 46, 304, 307, 309, 87, 306, 305];

    private const COMPATIBILITY = [
        'Flight Simulator 2020' => ['MSFS2020'],
        'Flight Simulator 2024' => ['MSFS2024'],
        'Flight Simulator 2020/24' => ['MSFS2020', 'MSFS2024'],
    ];

    // A feed returning far fewer items than we already track is treated as truncated, not as mass deletion
    private const MIN_FEED_COVERAGE = 0.8;

    // flightsim.to keeps some live addons off its map, so those are re-probed at most this often
    private const RECHECK_DAYS = 30;

    private const USER_AGENT = 'Where2Fly scenery sync';

    private array $stats = ['probed_live' => 0, 'probed_deleted' => 0, 'probed_unknown' => 0];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $processTime = microtime(true);

        $store = new FlightsimSceneryStore;
        if (! $store->ready()) {
            $this->error('MSFS2020/MSFS2024 simulators are missing');

            return Command::FAILURE;
        }

        $this->info('> Fetching flightsim.to map feeds...');
        [$feed, $paidIds, $healthy] = $this->fetchFeeds();
        if (empty($feed) && empty($paidIds)) {
            $this->error('No items fetched, aborting');

            return Command::FAILURE;
        }

        $rowsByAddon = $store->loadRows();
        $trackedAddons = $rowsByAddon->filter(fn ($rows) => $rows->contains(fn ($row) => FlightsimSceneryStore::isTracked($row)))->count();
        $complete = $healthy && count($feed) + count($paidIds) >= self::MIN_FEED_COVERAGE * $trackedAddons;
        if (! $complete) {
            $this->warn('Feeds incomplete (' . count($feed) . ' items, ' . $trackedAddons . ' tracked) — skipping all deletions');
        }

        $this->info('> Syncing ' . count($feed) . ' sceneries...');
        $store->sync($feed, $rowsByAddon, $complete, fn () => SceneryHelper::airportIndex());
        foreach ($store->unresolved as $addonId => $title) {
            $this->line("  Unresolved: #$addonId $title", verbosity: 'v');
        }

        if ($complete) {
            $rowsByAddon->intersectByKeys($paidIds)->each(fn ($rows) => $store->removePaid($rows));
            $this->probeUnlisted($rowsByAddon->diffKeys($feed)->diffKeys($paidIds));
        }

        $this->info('> Done in ' . round(microtime(true) - $processTime) . ' seconds: ' . collect($store->stats + $this->stats)->map(fn ($count, $key) => "$key=$count")->implode(', '));

        return $complete ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * The free addons of every category feed by addon id, the ids of the paid ones, and whether all feeds answered.
     *
     * @return array{0: array<int, array>, 1: array<int, true>, 2: bool}
     */
    private function fetchFeeds(): array
    {
        $feed = [];
        $paidIds = [];
        $healthy = true;

        foreach (self::CATEGORIES as $category) {
            try {
                $response = Http::withUserAgent(self::USER_AGENT)->timeout(60)->retry(2, 5000, throw: false)
                    ->get(self::FEED_URL, ['category' => $category]);
            } catch (ConnectionException) {
                $response = null;
            }

            $items = $response?->successful() && $response->json('success') === true ? $response->json('data') : null;
            if (! is_array($items) || empty($items)) {
                $this->warn("Category $category feed failed" . ($response ? ' with HTTP ' . $response->status() : ''));
                $healthy = false;

                continue;
            }

            foreach ($items as $item) {
                if (! isset($item['id'], $item['link'], $item['latitude'], $item['longitude']) || ! is_numeric($item['id'])) {
                    continue;
                }

                if (filter_var($item['is_payware'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $paidIds[(int) $item['id']] = true;

                    continue;
                }

                // Only what the sync needs — the raw feeds are several MB of JSON
                $feed[(int) $item['id']] = [
                    'title' => (string) ($item['title'] ?? ''),
                    'code' => (string) ($item['code'] ?? ''),
                    'developer' => trim((string) ($item['developer'] ?? '')),
                    'latitude' => (float) $item['latitude'],
                    'longitude' => (float) $item['longitude'],
                    'simulators' => self::COMPATIBILITY[(string) ($item['compatibility'] ?? '')] ?? null,
                    // Any slug resolves on flightsim.to, so truncating to the column width keeps the link working
                    'link' => mb_substr((string) $item['link'], 0, 255),
                ];
            }
        }

        return [$feed, $paidIds, $healthy];
    }

    /**
     * Addons missing from every feed are only deleted once their page 404s — flightsim.to leaves
     * some live addons off the map entirely. Rate-limited and re-checked monthly to stay polite.
     */
    private function probeUnlisted(Collection $rowsByAddon): void
    {
        $recheckBefore = now()->subDays(self::RECHECK_DAYS);
        $candidates = $rowsByAddon
            ->map(fn ($rows) => $rows->max('source_checked_at'))
            ->filter(fn ($checkedAt) => $checkedAt === null || $checkedAt < $recheckBefore->toDateTimeString())
            ->sort()
            ->take(max(0, (int) $this->option('probe-limit')));

        $first = true;
        foreach ($candidates->keys() as $addonId) {
            if (! $first) {
                Sleep::for(1)->second();
            }
            $first = false;

            try {
                // Without a slug flightsim.to serves its 200 app shell for any id; with one (any one) a deleted addon 404s
                $status = Http::withUserAgent(self::USER_AGENT)->timeout(10)->get(self::ADDON_URL . $addonId . '/addon')->status();
            } catch (ConnectionException) {
                $status = 0;
            }

            $ids = $rowsByAddon[$addonId]->pluck('id');
            if ($status === 404 || $status === 410) {
                Scenery::whereIn('id', $ids)->delete();
                $this->stats['probed_deleted']++;
            } elseif ($status >= 200 && $status < 300) {
                Scenery::whereIn('id', $ids)->update(['source_checked_at' => now()]);
                // What a person entered as payware stays theirs: as ours it would be removed for being paid
                Scenery::whereIn('id', $ids)->where('payware', '!=', 1)->update(['source' => 'flightsim.to', 'source_reference_id' => $addonId]);
                $this->stats['probed_live']++;
            } else {
                $this->stats['probed_unknown']++;
                if ($status === 429) {
                    $this->warn('flightsim.to rate-limited the probe, stopping for this run');
                    break;
                }
            }
        }
    }
}
