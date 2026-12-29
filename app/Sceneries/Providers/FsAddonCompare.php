<?php

namespace App\Sceneries\Providers;

use App\Sceneries\SceneryItem;
use App\Sceneries\SceneryPage;
use App\Sceneries\SceneryProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Paid and free sceneries with live prices from FSAddonCompare, asked every time an airport is opened.
 */
class FsAddonCompare implements SceneryProvider
{
    private const LOOKUP_URL = 'https://api.fsaddoncompare.com/partner/search/icao/';

    // Irrelevant addons or duplicates
    private const IGNORED_DEVELOPERS = ['microsoft', 'va systems'];

    private const OFFICIAL_STORES = ['simmarket.com', 'aerosoft.com', 'orbxdirect.com', 'flightsim.to', 'contrail.shop'];

    public function source(): string
    {
        return 'fsaddoncompare';
    }

    public function enabled(): bool
    {
        return filled(config('app.fsaddoncompare_key'));
    }

    public function simulators(): array
    {
        // Its names for them happen to be our own
        return ['MSFS2020', 'MSFS2024'];
    }

    public function linkPattern(): ?string
    {
        // We store the shop's link, not theirs
        return null;
    }

    public function lookupInterval(): int
    {
        return 0;
    }

    public function claimLookup(string $icao): bool
    {
        return true;
    }

    public function sendLookup(PendingRequest $request, string $icao, int $page = 1): mixed
    {
        return $request->withHeaders(['Authorization' => config('app.fsaddoncompare_key')])->timeout(5)->get(self::LOOKUP_URL . $icao);
    }

    public function readLookup(mixed $response): ?SceneryPage
    {
        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }

        // "results" is null when the airport is unknown to FSAddonCompare, which still comes back as a 200
        $body = json_decode($response->body(), false);
        $items = [];
        foreach (is_object($body) ? ($body->results ?? []) : [] as $product) {
            if (! in_array(strtolower($product->developer), self::IGNORED_DEVELOPERS)) {
                array_push($items, ...$this->items($product));
            }
        }

        return new SceneryPage($items);
    }

    /**
     * One item per simulator, since shops, prices and links differ between them.
     *
     * @return list<SceneryItem>
     */
    private function items(object $product): array
    {
        $items = [];
        foreach (array_intersect($product->simulatorVersions, $this->simulators()) as $simulator) {
            $stores = array_filter((array) $product->prices, fn ($store) => in_array($simulator, $store->simulatorVersions ?? []));
            $link = $this->officialLink($stores);
            if ($link === null) {
                continue;
            }

            $cheapest = $this->cheapest($stores);
            $payware = $cheapest->currencyPrice->EUR > 0;

            $items[] = new SceneryItem(
                reference: (string) $product->id,
                developer: $product->developer,
                link: $link,
                payware: $payware,
                simulators: [$simulator],
                offer: [
                    'link' => $product->link,
                    'cheapestStore' => $cheapest->store,
                    'cheapestPrice' => $cheapest->currencyPrice,
                    'onSale' => $cheapest->onSale ?? null,
                    'oldPrice' => $cheapest->currencyOldPrice ?? null,
                    'ratingAverage' => $product->ratingAverage,
                    'payware' => $payware,
                ],
            );
        }

        return $items;
    }

    /**
     * The link of the first shop that is the developer's own or a known one.
     */
    private function officialLink(array $stores): ?string
    {
        foreach ($stores as $store) {
            if ($store->isDeveloper || array_filter(self::OFFICIAL_STORES, fn ($domain) => str_contains($store->link, $domain))) {
                return $this->embeddedUrl($store->link) ?: null;
            }
        }

        return null;
    }

    private function cheapest(array $stores): object
    {
        return array_reduce($stores, fn ($cheapest, $store) => $cheapest === null || $store->currencyPrice->EUR < $cheapest->currencyPrice->EUR ? $store : $cheapest);
    }

    /**
     * Their links are redirects that carry the shop's own address.
     */
    private function embeddedUrl(string $url): ?string
    {
        parse_str((string) parse_url(urldecode($url), PHP_URL_QUERY), $query);

        return isset($query['url']) ? str_replace(['www.', '?ref=fsaddoncompare'], '', $query['url']) : null;
    }
}
