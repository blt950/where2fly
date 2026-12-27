<?php

namespace App\Helpers;

use App\Models\Scenery;
use App\Models\SceneryDeveloper;
use App\Models\Simulator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Writes free flightsim.to addons to the sceneries table, whether they come from the API or the map feeds.
 *
 * An item is ['title', 'code', 'developer', 'latitude', 'longitude', 'simulators' (shortened names, null if unknown), 'link'].
 */
class FlightsimSceneryStore
{
    private const API_SIMULATORS = ['msfs2020' => 'MSFS2020', 'msfs2024' => 'MSFS2024'];

    public array $stats = [
        'created' => 0, 'adopted' => 0, 'simulators_added' => 0, 'simulators_removed' => 0, 'links_updated' => 0,
        'payware_updated' => 0, 'paid_removed' => 0, 'unresolved' => 0, 'unknown_compatibility' => 0,
    ];

    /** @var array<int, string> Titles by addon id of what couldn't be tied to an airport */
    public array $unresolved = [];

    private Collection $simulatorIds;

    public function __construct()
    {
        $this->simulatorIds = Simulator::whereIn('shortened_name', self::API_SIMULATORS)->pluck('id', 'shortened_name');
    }

    public function ready(): bool
    {
        return $this->simulatorIds->count() === count(self::API_SIMULATORS);
    }

    /**
     * Store addons from an API search. $airportIndex defaults to only the airports these addons name.
     *
     * @throws LockTimeoutException
     */
    public function storeFromApi(array $addons, array $knownIdents = [], ?array $airportIndex = null): void
    {
        $items = self::itemsFromApi($addons);
        if (empty($items) || ! $this->ready()) {
            return;
        }

        // Two airports opened at once can return the same addon, which would be inserted twice
        Cache::lock('fsto-store', 30)->block(5, function () use ($items, $knownIdents, $airportIndex) {
            $this->sync($items, $this->loadRows(array_keys($items)), true, fn () => $airportIndex ?? self::indexFor($items, $knownIdents));

            Scenery::query()->toBase()->where('source', 'flightsim.to')->whereIn('source_reference_id', array_keys($items))
                ->update(['source_checked_at' => now()]);
        });
    }

    /**
     * Every MSFS row tied to a flightsim.to addon — by tracked reference or by its link — grouped by addon id.
     * FSAC rows are excluded: their source_reference_id is an FSAC product id.
     *
     * @return Collection<int, Collection<int, object>>
     */
    public function loadRows(?array $addonIds = null): Collection
    {
        return Scenery::query()->toBase()
            ->select('id', 'scenery_developer_id', 'simulator_id', 'link', 'payware', 'published', 'source', 'source_reference_id', 'source_checked_at')
            ->whereIn('simulator_id', $this->simulatorIds->values())
            ->where(fn ($query) => $query->whereNull('source')->orWhere('source', '!=', 'fsaddoncompare'))
            ->where(fn ($query) => $query->where('link', 'like', '%flightsim.to/%')
                ->orWhere(fn ($query) => $query->where('source', 'flightsim.to')->whereNotNull('source_reference_id')))
            ->when($addonIds !== null, fn ($query) => $query->where(fn ($query) => $query
                ->where(fn ($query) => $query->where('source', 'flightsim.to')->whereIn('source_reference_id', $addonIds))
                ->orWhere('link', 'regexp', 'flightsim[.]to/(addon|file)/(' . implode('|', array_map('intval', $addonIds)) . ')([^0-9]|$)')))
            ->get()
            ->groupBy(fn ($row) => $row->source === 'flightsim.to' && $row->source_reference_id
                ? (int) $row->source_reference_id
                : SceneryHelper::flightsimAddonId($row->link))
            ->forget('');
    }

    public static function isTracked(object $row, ?int $addonId = null): bool
    {
        return $row->source === 'flightsim.to' && $row->source_reference_id !== null
            && ($addonId === null || (int) $row->source_reference_id === $addonId);
    }

    /**
     * @param  array<int, array>  $items  by addon id
     * @param  callable(): array  $airportIndex  only called when there is something new to place
     */
    public function sync(array $items, Collection $rowsByAddon, bool $allowRemovals, callable $airportIndex): void
    {
        $newRows = [];
        $index = null;

        foreach ($items as $addonId => $item) {
            $simulators = $item['simulators'] === null ? null : array_map(fn ($name) => $this->simulatorIds[$name], $item['simulators']);

            if ($rowsByAddon->has($addonId)) {
                $this->syncExisting($addonId, $item, $rowsByAddon[$addonId], $simulators, $allowRemovals);
            } elseif ($simulators === null) {
                $this->stats['unknown_compatibility']++;
            } else {
                $index ??= $airportIndex();
                array_push($newRows, ...$this->rowsForNewItem($addonId, $item, $simulators, $index));
            }
        }

        foreach (array_chunk($newRows, 500) as $chunk) {
            Scenery::insert($chunk);
        }
    }

    /**
     * Drop the rows of an addon that is now sold: paid scenery comes from FSAddonCompare. What a person
     * entered as payware stays, and so does scenery bundled with the simulator (-1).
     */
    public function removePaid(Collection $rows): void
    {
        $stale = $rows->filter(fn ($row) => (int) $row->payware !== -1 && ($row->source === 'flightsim.to' || ! $row->payware));
        if ($stale->isNotEmpty()) {
            $this->stats['paid_removed'] += Scenery::whereIn('id', $stale->pluck('id'))->delete();
        }
    }

    /**
     * @return array<int, array> items by addon id
     */
    private static function itemsFromApi(array $addons): array
    {
        $items = [];
        foreach ($addons as $addon) {
            if (! is_numeric($addon['id'] ?? null) || empty($addon['link'])) {
                continue;
            }

            $coordinates = array_map('trim', explode(',', (string) ($addon['coordinates'] ?? '')));
            $located = count($coordinates) === 2 && is_numeric($coordinates[0]) && is_numeric($coordinates[1])
                && abs((float) $coordinates[0]) <= 90 && abs((float) $coordinates[1]) <= 180;
            $simulators = array_values(array_intersect_key(self::API_SIMULATORS, array_flip(array_filter((array) ($addon['simulator'] ?? []), 'is_string'))));

            $items[(int) $addon['id']] = [
                'title' => (string) ($addon['title'] ?? ''),
                'code' => (string) ($addon['icao'] ?? ''),
                'developer' => mb_substr(trim((string) ($addon['author']['name'] ?? '')), 0, 255),
                'latitude' => $located ? (float) $coordinates[0] : null,
                'longitude' => $located ? (float) $coordinates[1] : null,
                'simulators' => $simulators ?: null,
                'link' => mb_substr((string) $addon['link'], 0, 255),
            ];
        }

        return $items;
    }

    /**
     * Only the airports the items could mean: the full index is far too heavy for a visitor's request.
     */
    private static function indexFor(array $items, array $idents): array
    {
        foreach ($items as $item) {
            $idents[] = strtoupper(trim($item['code']));
            array_push($idents, ...SceneryHelper::icaoTokens(mb_strtoupper($item['title'])));
        }

        return SceneryHelper::airportIndex(array_values(array_unique(array_filter($idents))));
    }

    /**
     * Adopt the addon's rows, refresh their link, and match the simulator rows to the source's compatibility.
     * Duplicate rows for one simulator are collapsed, since flightsim.to is now the source of truth for them.
     */
    private function syncExisting(int $addonId, array $item, Collection $rows, ?array $simulators, bool $allowRemovals): void
    {
        $now = now();

        $untracked = $rows->reject(fn ($row) => self::isTracked($row, $addonId));
        if ($untracked->isNotEmpty()) {
            Scenery::whereIn('id', $untracked->pluck('id'))->update(['source' => 'flightsim.to', 'source_reference_id' => $addonId, 'updated_at' => $now]);
            $this->stats['adopted']++;
        }

        $staleLinks = $rows->where('link', '!=', $item['link']);
        if ($staleLinks->isNotEmpty()) {
            Scenery::whereIn('id', $staleLinks->pluck('id'))->update(['link' => $item['link'], 'updated_at' => $now]);
            $this->stats['links_updated']++;
        }

        // Only free addons get here. -1 marks a scenery bundled with the sim, which no store flag should override
        $wrongPayware = $rows->filter(fn ($row) => (int) $row->payware === 1);
        if ($wrongPayware->isNotEmpty()) {
            Scenery::whereIn('id', $wrongPayware->pluck('id'))->update(['payware' => false, 'updated_at' => $now]);
            $this->stats['payware_updated']++;
        }

        if ($simulators === null) {
            return;
        }

        // Keep one row per simulator, preferring a published one, then the oldest
        $keep = $rows->sortBy(fn ($row) => [$row->published ? 0 : 1, $row->id])->unique('simulator_id');
        $surplus = $rows->whereNotIn('id', $keep->pluck('id'))->concat($keep->whereNotIn('simulator_id', $simulators));
        if ($allowRemovals && $surplus->isNotEmpty()) {
            Scenery::whereIn('id', $surplus->pluck('id'))->delete();
            $this->stats['simulators_removed'] += $surplus->count();
        }

        $missing = array_diff($simulators, $keep->pluck('simulator_id')->all());
        foreach ($missing as $simulatorId) {
            // An item an admin hid stays hidden on its new simulator too
            $published = $rows->contains(fn ($row) => (bool) $row->published);
            Scenery::insert([$this->row($addonId, $item, $rows->first()->scenery_developer_id, $simulatorId, $published)]);
            $this->stats['simulators_added']++;
        }
    }

    /**
     * Scenery rows for an addon we haven't seen before, or none if it can't be tied to an airport.
     */
    private function rowsForNewItem(int $addonId, array $item, array $simulators, array $index): array
    {
        $airport = SceneryHelper::resolveAirport($item['code'], $item['title'], $item['latitude'], $item['longitude'], $index);
        if (! $airport || $item['developer'] === '') {
            $this->stats['unresolved']++;
            $this->unresolved[$addonId] = $item['title'];

            return [];
        }

        $developer = SceneryDeveloper::firstOrCreate(
            ['icao' => $airport['icao'], 'developer' => $item['developer']],
            ['airport_id' => $airport['id']],
        );
        $this->stats['created']++;

        return array_map(fn ($simulatorId) => $this->row($addonId, $item, $developer->id, $simulatorId, true), $simulators);
    }

    private function row(int $addonId, array $item, int $developerId, int $simulatorId, bool $published): array
    {
        return [
            'scenery_developer_id' => $developerId,
            'simulator_id' => $simulatorId,
            'link' => $item['link'],
            'payware' => false,
            'published' => $published,
            'source' => 'flightsim.to',
            'source_reference_id' => $addonId,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
