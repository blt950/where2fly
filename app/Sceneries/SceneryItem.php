<?php

namespace App\Sceneries;

/**
 * One scenery as a provider describes it, in the form every provider translates to.
 */
final readonly class SceneryItem
{
    /**
     * @param  string  $reference  the provider's own id. Stored in a numeric column, so text ids need a migration
     * @param  list<string>|null  $simulators  shortened names, null if the provider didn't say
     * @param  string|null  $icao  the airport, if the provider names one
     * @param  array|null  $offer  live prices, shown instead of our stored copy: link, cheapestStore, cheapestPrice, onSale, oldPrice, ratingAverage, payware
     * @param  bool  $excluded  not something we list: a sync skips it and removes our rows for it
     */
    public function __construct(
        public string $reference,
        public string $developer,
        public string $link,
        public bool $payware,
        public ?array $simulators,
        public string $title = '',
        public ?string $icao = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public ?array $offer = null,
        public bool $excluded = false,
    ) {}
}
