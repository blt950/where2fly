<?php

namespace App\Sceneries;

use App\Models\Airport;
use App\Models\Scenery;
use App\Models\SceneryDeveloper;
use App\Models\Simulator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

use function Illuminate\Support\defer;

/**
 * The sceneries shown when a visitor opens an airport: every provider is asked at once, what they
 * answer is stored, and live offers are shown together with our own rows.
 */
class SceneryLookup
{
    private const MAX_PAGES = 3;

    /** @var array<string, list<array>> what is shown, by simulator */
    private array $shown = [];

    // What is already listed, so that another provider's or our own copy of it isn't
    private array $seenReferences = [];

    private array $seenLinks = [];

    /** @var array<int, array<string, string>> by simulator and developer, the source that offers their paid scenery */
    private array $seenPaywareDevelopers = [];

    private function __construct(private Airport $airport) {}

    /**
     * @return array<string, list<array>> sceneries by the simulator's shortened name
     */
    public static function at(Airport $airport): array
    {
        $lookup = new self($airport);
        foreach ($lookup->ask() as [$provider, $page]) {
            $lookup->addOffers($provider, $lookup->take($provider, $page));
        }
        $lookup->addStored();

        return $lookup->sorted();
    }

    /**
     * @return list<array{0: SceneryProvider, 1: ?SceneryPage}>
     */
    private function ask(): array
    {
        $providers = array_values(array_filter(SceneryProviders::enabled(), $this->begin(...)));
        if (empty($providers)) {
            return [];
        }

        $responses = Http::pool(function (Pool $pool) use ($providers) {
            foreach ($providers as $provider) {
                $provider->sendLookup($pool->as($provider->source()), $this->airport->icao);
            }
        });

        return array_map(fn ($provider) => [$provider, $provider->readLookup($responses[$provider->source()] ?? null)], $providers);
    }

    /**
     * Whether to ask this provider now. Claims the airport, so simultaneous visitors send one request between them.
     */
    private function begin(SceneryProvider $provider): bool
    {
        if ($provider->lookupInterval() > 0 && ! Cache::add($this->key($provider), true, 60)) {
            return false;
        }

        if (! $provider->claimLookup($this->airport->icao)) {
            Cache::forget($this->key($provider));

            return false;
        }

        return true;
    }

    /**
     * Store the first page, and any others once the visitor has their answer.
     *
     * @return list<array{0: SceneryItem, 1: Scenery}>
     */
    private function take(SceneryProvider $provider, ?SceneryPage $page): array
    {
        $recorded = $page ? $this->store($provider, $page) : null;

        if ($recorded !== null && $page->pages > 1) {
            defer(fn () => $this->settle($provider, $this->takeRest($provider, $page->pages)))->always();
        } else {
            $this->settle($provider, $recorded !== null);
        }

        return $recorded ?? [];
    }

    private function takeRest(SceneryProvider $provider, int $pages): bool
    {
        // What is beyond MAX_PAGES would be the same tomorrow, so it doesn't make the lookup incomplete
        for ($number = 2; $number <= min($pages, self::MAX_PAGES); $number++) {
            if (! $provider->claimLookup($this->airport->icao)) {
                return false;
            }

            try {
                $response = $provider->sendLookup(Http::createPendingRequest(), $this->airport->icao, $number);
            } catch (ConnectionException) {
                $response = null;
            }

            $page = $provider->readLookup($response);
            if (! $page || $this->store($provider, $page) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array{0: SceneryItem, 1: Scenery}>|null null if another write was in the way
     */
    private function store(SceneryProvider $provider, SceneryPage $page): ?array
    {
        $store = new SceneryStore($provider);
        if (! $provider instanceof SyncsCatalogue) {
            return $store->record($page->items, $this->airport);
        }

        try {
            $store->sync($page->items, [$this->airport->icao]);
        } catch (LockTimeoutException) {
            return null;
        }

        return [];
    }

    /**
     * A failed or cut-off lookup is forgotten, so the next visitor tries again.
     */
    private function settle(SceneryProvider $provider, bool $complete): void
    {
        if ($provider->lookupInterval() > 0) {
            $complete
                ? Cache::put($this->key($provider), true, $provider->lookupInterval())
                : Cache::forget($this->key($provider));
        }
    }

    private function key(SceneryProvider $provider): string
    {
        return 'scenery-lookup:' . $provider->source() . ':' . $this->airport->icao;
    }

    /**
     * Show a provider's live offers, except what a provider before it already listed.
     *
     * @param  list<array{0: SceneryItem, 1: Scenery}>  $recorded
     */
    private function addOffers(SceneryProvider $provider, array $recorded): void
    {
        $offers = array_filter($recorded, fn ($entry) => $entry[0]->offer !== null && ! $this->isListed($entry[1], $entry[0]->payware));

        foreach ($offers as [$item, $scenery]) {
            $this->show($scenery, $item->offer);

            $this->seenReferences[$provider->source()][] = $item->reference;
            $this->seenLinks[$scenery->simulator_id][] = SceneryProviders::comparableLink($item->link);
            if ($item->payware) {
                $this->seenPaywareDevelopers[$scenery->simulator_id][mb_strtolower($item->developer)] ??= $provider->source();
            }
        }
    }

    /**
     * Add our own rows for what no provider listed just now, which includes what one has delisted.
     */
    private function addStored(): void
    {
        $developers = SceneryDeveloper::where('icao', $this->airport->icao)
            ->with(['sceneries' => fn ($query) => $query->where('published', true), 'sceneries.simulator'])->get();

        foreach ($developers as $developer) {
            foreach ($developer->sceneries as $scenery) {
                if (! $this->isListed($scenery->setRelation('developer', $developer), (int) $scenery->payware === 1)) {
                    $this->show($scenery);
                    $this->seenLinks[$scenery->simulator_id][] = SceneryProviders::comparableLink($scenery->link);
                }
            }
        }
    }

    /**
     * Whether it's shown already: the same product, the same link, or paid scenery by a developer whose paid one is.
     * The last is a guess between sources: within one, the reference tells a developer's products apart.
     */
    private function isListed(Scenery $scenery, bool $payware): bool
    {
        $offeredBy = $this->seenPaywareDevelopers[$scenery->simulator_id][mb_strtolower($scenery->developer->developer)] ?? null;

        // Providers' ids overlap, so a reference only counts within its source
        return in_array((string) $scenery->source_reference_id, $this->seenReferences[$scenery->source] ?? [], true)
            || in_array(SceneryProviders::comparableLink($scenery->link), $this->seenLinks[$scenery->simulator_id] ?? [], true)
            || ($payware && $offeredBy !== null && $offeredBy !== $scenery->source);
    }

    private function show(Scenery $scenery, ?array $offer = null): void
    {
        $this->shown[$scenery->simulator->shortened_name][] = [
            'id' => $scenery->id,
            'developer' => $scenery->developer->developer,
            'link' => $offer['link'] ?? $scenery->link,
            'linkDomain' => $offer ? null : parse_url($scenery->link, PHP_URL_HOST),
            'cheapestStore' => $offer['cheapestStore'] ?? $scenery->developer->developer,
            'cheapestPrice' => $offer['cheapestPrice'] ?? null,
            'onSale' => $offer['onSale'] ?? null,
            'oldPrice' => $offer['oldPrice'] ?? null,
            'ratingAverage' => $offer['ratingAverage'] ?? null,
            'payware' => $offer['payware'] ?? $scenery->payware,
            // Named after the first provider with offers; the card reads it as "has live prices"
            'fsac' => $offer !== null,
        ];
    }

    /**
     * Simulators in their own order, and in each: bundled, payware, then freeware, by developer.
     */
    private function sorted(): array
    {
        $rank = fn ($scenery) => (int) $scenery['payware'] === -1 ? 0 : ($scenery['payware'] ? 1 : 2);
        foreach ($this->shown as &$sceneries) {
            usort($sceneries, fn ($a, $b) => [$rank($a), $a['developer']] <=> [$rank($b), $b['developer']]);
        }
        unset($sceneries);

        $order = Simulator::pluck('order', 'shortened_name');
        uksort($this->shown, fn ($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        return $this->shown;
    }
}
