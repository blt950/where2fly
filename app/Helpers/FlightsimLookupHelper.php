<?php

namespace App\Helpers;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * The flightsim.to lookup made when a visitor opens an airport, at most once a day per airport.
 */
class FlightsimLookupHelper
{
    private const MAX_PAGES = 3;

    /**
     * Whether to search for this airport now. Claims it, so simultaneous visitors send one search between them.
     */
    public static function begin(string $icao): bool
    {
        // OurAirports' own idents (US-4027) are unknown to flightsim.to
        if (! FlightsimApiHelper::enabled() || preg_match('/^[A-Z]{2}-\d+$/', $icao) || ! Cache::add(self::key($icao), true, 60)) {
            return false;
        }

        if (! FlightsimApiHelper::claimSearch()) {
            Cache::forget(self::key($icao));

            return false;
        }

        return true;
    }

    /**
     * Store what the search found. A failed or cut-off one is forgotten, so the next visitor tries again.
     */
    public static function finish(string $icao, mixed $response): void
    {
        $result = FlightsimApiHelper::readSearch($response);
        $complete = $result !== null;

        if ($result) {
            $addons = $result['addons'];
            if ($result['pages'] > 1) {
                $rest = FlightsimApiHelper::searchPages(self::filters($icao), 2, self::MAX_PAGES);
                array_push($addons, ...$rest['addons']);
                // More than MAX_PAGES would be the same tomorrow, so only a failed page is worth another try
                $complete = $rest['complete'] || count($addons) >= self::MAX_PAGES * FlightsimApiHelper::PER_PAGE;
            }

            try {
                (new FlightsimSceneryStore)->storeFromApi($addons, [$icao]);
            } catch (LockTimeoutException) {
                $complete = false;
            }
        }

        $complete ? Cache::put(self::key($icao), true, now()->addDay()) : Cache::forget(self::key($icao));
    }

    /**
     * The free text search: it covers the ICAO field, which many creators leave empty, plus title and keywords.
     */
    public static function filters(string $icao): array
    {
        return ['q' => $icao];
    }

    private static function key(string $icao): string
    {
        return 'fsto-looked-up:' . $icao;
    }
}
