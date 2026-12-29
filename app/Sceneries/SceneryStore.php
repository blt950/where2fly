<?php

namespace App\Sceneries;

use App\Models\Airport;
use App\Models\Scenery;
use App\Models\SceneryDeveloper;
use App\Models\Simulator;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes one provider's items to the sceneries table. It touches that provider's rows, and rows
 * entered by people that link to it, but never another provider's.
 */
class SceneryStore
{
    public array $stats = [
        'created' => 0, 'adopted' => 0, 'simulators_added' => 0, 'simulators_removed' => 0, 'links_updated' => 0,
        'payware_updated' => 0, 'paid_removed' => 0, 'unresolved' => 0, 'unknown_compatibility' => 0,
    ];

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
    public function sync(array $items, array $knownIdents = [], ?array $airportIndex = null, bool $allowRemovals = true): void
    {
        if (empty($items)) {
            return;
        }
        $items = array_column($items, null, 'reference');

        $this->locked(function () use ($items, $knownIdents, $airportIndex, $allowRemovals) {
            $rowsByReference = $this->loadRows(array_keys($items));
            $newRows = [];

            foreach ($items as $reference => $item) {
                $simulators = $item->simulators === null ? null : $this->simulatorIds->only($item->simulators)->values()->all();

                if ($rowsByReference->has($reference)) {
                    $this->syncExisting($item, $rowsByReference[$reference], $simulators, $allowRemovals);
                } elseif (! $simulators) {
                    $this->stats['unknown_compatibility']++;
                } else {
                    $airportIndex ??= $this->indexFor($items, $knownIdents);
                    array_push($newRows, ...$this->rowsForNewItem($item, $simulators, $airportIndex));
                }
            }

            foreach (array_chunk($newRows, 500) as $chunk) {
                Scenery::insert($chunk);
            }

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
     * Give rows entered by people the provider and id their link points at, so they are rechecked with
     * its other rows and go if the provider does. What a person entered as payware stays theirs.
     *
     * @throws LockTimeoutException
     */
    public function linkRows(): int
    {
        return $this->locked(fn () => DB::transaction(function () {
            $linked = 0;
            foreach ($this->unclaimedRows()?->where('payware', '!=', 1)->get()->groupBy($this->referenceOf(...))->forget('') ?? [] as $reference => $rows) {
                $linked += Scenery::whereIn('id', $rows->pluck('id'))->update(['source' => $this->source, 'source_reference_id' => $reference]);
            }

            return $linked;
        }));
    }

    /**
     * The provider's rows, and unclaimed ones that link to it, grouped by reference.
     *
     * @param  list<string|int>|null  $references  only these
     * @return Collection<string, Collection<int, object>>
     */
    public function loadRows(?array $references = null): Collection
    {
        $tracked = $this->rows()->where('source', $this->source)->whereNotNull('source_reference_id')
            ->when($references !== null, fn ($query) => $query->whereIn('source_reference_id', $references))
            ->get();
        $unclaimed = $this->unclaimedRows()?->get() ?? collect();

        $rows = $tracked->concat($unclaimed)->groupBy($this->referenceOf(...))->forget('');

        return $references === null ? $rows : $rows->only($references);
    }

    public function isTracked(object $row): bool
    {
        return $row->source === $this->source && $row->source_reference_id !== null;
    }

    /**
     * Drop the rows of an addon that is now sold, for a provider we only take free ones from. What a person
     * entered as payware stays, and so does scenery bundled with the simulator (-1).
     */
    public function removePaid(Collection $rows): void
    {
        $stale = $rows->filter(fn ($row) => (int) $row->payware !== -1 && ($row->source === $this->source || ! $row->payware));
        if ($stale->isNotEmpty()) {
            $this->stats['paid_removed'] += Scenery::whereIn('id', $stale->pluck('id'))->delete();
        }
    }

    /**
     * Two visitors can be handed the same new item at once, which would be inserted twice.
     */
    private function locked(Closure $write): mixed
    {
        return Cache::lock('scenery-store:' . $this->source, 30)->block(5, $write);
    }

    private function rows(): Builder
    {
        return Scenery::query()->toBase()
            ->select('id', 'scenery_developer_id', 'simulator_id', 'link', 'payware', 'published', 'source', 'source_reference_id', 'source_checked_at')
            ->whereIn('simulator_id', $this->simulatorIds->values());
    }

    /**
     * Rows of no provider with a link to this one, or null if its links can't be told apart.
     */
    private function unclaimedRows(): ?Builder
    {
        $pattern = $this->provider->linkPattern();

        return $pattern === null ? null : $this->rows()
            ->where(fn ($query) => $query->whereNull('source')->orWhereNotIn('source', SceneryProviders::sources()))
            ->where('link', 'regexp', $pattern);
    }

    private function referenceOf(object $row): ?string
    {
        return $this->isTracked($row) ? (string) $row->source_reference_id : SceneryProviders::referenceIn($this->provider, $row->link);
    }

    /**
     * Only the airports the items could mean: the full index is far too heavy for a visitor's request.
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
     * Adopt the item's rows, refresh their link, and match the simulator rows to the item's.
     * Duplicate rows for one simulator are collapsed, since the provider is now the source of truth for them.
     */
    private function syncExisting(SceneryItem $item, Collection $rows, ?array $simulators, bool $allowRemovals): void
    {
        $now = now();

        $untracked = $rows->reject($this->isTracked(...));
        if ($untracked->isNotEmpty()) {
            Scenery::whereIn('id', $untracked->pluck('id'))->update(['source' => $this->source, 'source_reference_id' => $item->reference, 'updated_at' => $now]);
            $this->stats['adopted']++;
        }

        $staleLinks = $rows->where('link', '!=', $item->link);
        if ($staleLinks->isNotEmpty()) {
            Scenery::whereIn('id', $staleLinks->pluck('id'))->update(['link' => $item->link, 'updated_at' => $now]);
            $this->stats['links_updated']++;
        }

        // -1 marks a scenery bundled with the sim, which no store flag should override
        $wrongPayware = $rows->filter(fn ($row) => (int) $row->payware !== -1 && (bool) $row->payware !== $item->payware);
        if ($wrongPayware->isNotEmpty()) {
            Scenery::whereIn('id', $wrongPayware->pluck('id'))->update(['payware' => $item->payware, 'updated_at' => $now]);
            $this->stats['payware_updated']++;
        }

        if (! $simulators) {
            return;
        }

        // Keep one row per simulator, preferring a published one, then the oldest
        $keep = $rows->sortBy(fn ($row) => [$row->published ? 0 : 1, $row->id])->unique('simulator_id');
        $surplus = $rows->whereNotIn('id', $keep->pluck('id'))->concat($keep->whereNotIn('simulator_id', $simulators));
        if ($allowRemovals && $surplus->isNotEmpty()) {
            Scenery::whereIn('id', $surplus->pluck('id'))->delete();
            $this->stats['simulators_removed'] += $surplus->count();
        }

        // An item an admin hid stays hidden on its new simulator too
        $published = $rows->contains(fn ($row) => (bool) $row->published);
        foreach (array_diff($simulators, $keep->pluck('simulator_id')->all()) as $simulatorId) {
            Scenery::insert([$this->row($item, $rows->first()->scenery_developer_id, $simulatorId, $published)]);
            $this->stats['simulators_added']++;
        }
    }

    /**
     * Rows for an item we haven't seen before, or none if it can't be tied to an airport.
     */
    private function rowsForNewItem(SceneryItem $item, array $simulators, array $index): array
    {
        $airport = AirportMatcher::resolve($item->icao, $item->title, $item->latitude, $item->longitude, $index);
        if (! $airport || $item->developer === '') {
            $this->stats['unresolved']++;
            $this->unresolved[$item->reference] = $item->title;

            return [];
        }

        $developer = SceneryDeveloper::firstOrCreate(
            ['icao' => $airport['icao'], 'developer' => $item->developer],
            ['airport_id' => $airport['id']],
        );
        $this->stats['created']++;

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
