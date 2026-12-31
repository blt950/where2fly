<?php

namespace App\Sceneries;

use App\Models\Airport;
use App\Models\Scenery;
use App\Models\SceneryDeveloper;
use App\Models\Simulator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Writes one provider's items to the sceneries table, and never touches another provider's rows
 * or those entered by people.
 */
class SceneryStore
{
    /** @var array<string, int> rows written */
    public array $stats = ['created' => 0, 'updated' => 0, 'removed' => 0];

    /** @var array<string, string> Titles by reference of what couldn't be tied to an airport */
    public array $unresolved = [];

    private string $source;

    /** @var Collection<string, int> */
    private Collection $simulatorIds;

    public function __construct(private SceneryProvider $provider)
    {
        $this->source = $provider->source();
        $this->simulatorIds = Simulator::whereIn('shortened_name', $provider->simulators())->pluck('id', 'shortened_name');
    }

    /**
     * Make our copy of these catalogue items match, wherever their airports are.
     *
     * @param  list<SceneryItem>  $items
     * @param  list<string>  $knownIdents  airports they may be for, besides those they name
     * @param  array|null  $airportIndex  defaults to only the airports these items name
     *
     * @throws LockTimeoutException
     */
    public function sync(array $items, array $knownIdents = [], ?array $airportIndex = null): void
    {
        if (empty($items)) {
            return;
        }
        $items = array_column($items, null, 'reference');

        // Two visitors can be handed the same new item at once, which would be inserted twice
        Cache::lock('scenery-store:' . $this->source, 30)->block(5, function () use ($items, $knownIdents, $airportIndex) {
            $rowsByReference = $this->loadRows(array_keys($items));
            $newRows = [];

            foreach ($items as $reference => $item) {
                if ($item->excluded) {
                    $this->removeExcluded($rowsByReference->get($reference, collect()));

                    continue;
                }

                $simulators = $item->simulators === null ? null : $this->simulatorIds->only($item->simulators)->values()->all();

                if ($rowsByReference->has($reference)) {
                    $this->syncExisting($item, $rowsByReference[$reference], $simulators);
                } elseif ($simulators) {
                    $airportIndex ??= $this->indexFor($items, $knownIdents);
                    array_push($newRows, ...$this->rowsForNewItem($item, $simulators, $airportIndex));
                }
            }

            foreach (array_chunk($newRows, 500) as $chunk) {
                Scenery::insert($chunk);
            }
            $this->stats['created'] += count($newRows);

            Scenery::query()->toBase()->where('source', $this->source)->whereIn('source_reference_id', array_keys($items))
                ->update(['source_checked_at' => now()]);
        });
    }

    /**
     * Keep a copy of what a provider without a catalogue has at one airport. Nothing is removed:
     * the copy is what visitors get when the provider is down or no longer lists it.
     *
     * @param  list<SceneryItem>  $items
     * @return list<array{0: SceneryItem, 1: Scenery}> each item's row per simulator, with its developer and simulator
     */
    public function record(array $items, Airport $airport): array
    {
        if (empty($items)) {
            return [];
        }

        $developers = SceneryDeveloper::where('icao', $airport->icao)->with('sceneries')->get()
            ->keyBy(fn ($developer) => mb_strtolower($developer->developer));
        $simulators = Simulator::findMany($this->simulatorIds->values())->toBase()->keyBy('shortened_name');
        $others = array_diff(SceneryProviders::sources(), [$this->source]);
        $recorded = [];

        foreach ($items as $item) {
            foreach ($simulators->only($item->simulators ?? []) as $simulator) {
                $developer = $developers[mb_strtolower($item->developer)] ??= SceneryDeveloper::firstOrCreate(
                    ['icao' => $airport->icao, 'developer' => $item->developer],
                    ['airport_id' => $airport->id],
                );

                // An admin's edit makes a row a user contribution but keeps the reference
                $scenery = $developer->sceneries->first(fn ($row) => $row->simulator_id === $simulator->id
                    && (string) $row->source_reference_id === $item->reference && ! in_array($row->source, $others, true));

                if (! $scenery) {
                    $scenery = Scenery::create([
                        'scenery_developer_id' => $developer->id,
                        'simulator_id' => $simulator->id,
                        'link' => $item->link,
                        'payware' => $item->payware,
                        'published' => true,
                        'source' => $this->source,
                        'source_reference_id' => $item->reference,
                    ]);
                    $developer->sceneries->push($scenery);
                } elseif ($scenery->link !== $item->link) {
                    $scenery->update(['link' => $item->link]);
                }

                $recorded[] = [$item, $scenery->setRelation('developer', $developer)->setRelation('simulator', $simulator)];
            }
        }

        return $recorded;
    }

    /**
     * The provider's rows, grouped by reference.
     *
     * @param  list<string|int>|null  $references  only these
     * @return Collection<string, Collection<int, object>>
     */
    public function loadRows(?array $references = null): Collection
    {
        return Scenery::query()->toBase()
            ->select('id', 'scenery_developer_id', 'simulator_id', 'link', 'payware', 'published', 'source_reference_id', 'source_checked_at')
            ->where('source', $this->source)
            ->whereNotNull('source_reference_id')
            ->whereIn('simulator_id', $this->simulatorIds->values())
            ->when($references !== null, fn ($query) => $query->whereIn('source_reference_id', $references))
            ->get()->groupBy('source_reference_id');
    }

    /**
     * Only the airports the items could name: the full index is far too heavy for a visitor's request.
     */
    private function indexFor(array $items, array $idents): array
    {
        foreach ($items as $item) {
            $idents[] = strtoupper(trim((string) $item->icao));
            array_push($idents, ...AirportMatcher::icaoTokens(mb_strtoupper($item->title)));
        }

        return AirportMatcher::index(array_values(array_unique(array_filter($idents))));
    }

    /**
     * Refresh the link and price of the item's rows, and match the simulator rows to the item's.
     * Duplicate rows for one simulator are collapsed, since the provider is now the source of truth for them.
     */
    private function syncExisting(SceneryItem $item, Collection $rows, ?array $simulators): void
    {
        $now = now();

        $staleLinks = $rows->where('link', '!=', $item->link);
        if ($staleLinks->isNotEmpty()) {
            $this->stats['updated'] += Scenery::whereIn('id', $staleLinks->pluck('id'))->update(['link' => $item->link, 'updated_at' => $now]);
        }

        // -1 marks a scenery bundled with the sim, which no store flag should override
        $wrongPayware = $rows->filter(fn ($row) => (int) $row->payware !== -1 && (bool) $row->payware !== $item->payware);
        if ($wrongPayware->isNotEmpty()) {
            $this->stats['updated'] += Scenery::whereIn('id', $wrongPayware->pluck('id'))->update(['payware' => $item->payware, 'updated_at' => $now]);
        }

        if (! $simulators) {
            return;
        }

        // Keep one row per simulator, preferring a published one, then the oldest
        $keep = $rows->sortBy(fn ($row) => [$row->published ? 0 : 1, $row->id])->unique('simulator_id');
        $surplus = $rows->whereNotIn('id', $keep->pluck('id'))->concat($keep->whereNotIn('simulator_id', $simulators));
        if ($surplus->isNotEmpty()) {
            $this->stats['removed'] += Scenery::whereIn('id', $surplus->pluck('id'))->delete();
        }

        // An item an admin hid stays hidden on its new simulator too
        $published = $rows->contains(fn ($row) => (bool) $row->published);
        foreach (array_diff($simulators, $keep->pluck('simulator_id')->all()) as $simulatorId) {
            Scenery::insert([$this->row($item, $rows->first()->scenery_developer_id, $simulatorId, $published)]);
            $this->stats['created']++;
        }
    }

    private function removeExcluded(Collection $rows): void
    {
        // Scenery bundled with the simulator (-1) doesn't depend on a store
        $ids = $rows->where('payware', '!=', -1)->pluck('id');
        if ($ids->isNotEmpty()) {
            $this->stats['removed'] += Scenery::whereIn('id', $ids)->delete();
        }
    }

    /**
     * Rows for an item we haven't seen before, or none if it can't be tied to an airport.
     */
    private function rowsForNewItem(SceneryItem $item, array $simulators, array $index): array
    {
        $airport = AirportMatcher::resolve($item->icao, $item->title, $item->latitude, $item->longitude, $index);
        if (! $airport || $item->developer === '') {
            $this->unresolved[$item->reference] = $item->title;

            return [];
        }

        $developer = SceneryDeveloper::firstOrCreate(
            ['icao' => $airport['icao'], 'developer' => $item->developer],
            ['airport_id' => $airport['id']],
        );

        return array_map(fn ($simulatorId) => $this->row($item, $developer->id, $simulatorId, true), $simulators);
    }

    private function row(SceneryItem $item, int $developerId, int $simulatorId, bool $published): array
    {
        return [
            'scenery_developer_id' => $developerId,
            'simulator_id' => $simulatorId,
            'link' => $item->link,
            'payware' => $item->payware,
            'published' => $published,
            'source' => $this->source,
            'source_reference_id' => $item->reference,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
