<?php

namespace App\Helpers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;

/**
 * Client for flightsim.to's Partner API (https://flightsim.to/api/v1/docs).
 */
class FlightsimApiHelper
{
    public const SEARCH_URL = 'https://flightsim.to/api/v1/addon/search';

    public const ADDON_URL = 'https://flightsim.to/api/v1/addon/';

    // Helipads, static aircraft and ground handling share the category but aren't airport sceneries
    public const SUBCATEGORIES = [
        'airports', 'regional-airports', 'general-aviation-airports', 'bush-strips', 'small-island-airports',
        'mountain-airports', 'remote-airstrips', 'seaplane-bases', 'military-airbases',
    ];

    // The API's maximum
    public const PER_PAGE = 50;

    // flightsim.to allows 60 for the whole app, every visitor together
    public const SEARCHES_PER_MINUTE = 50;

    private const LIMITER = 'fsto-search';

    private const PAUSED = 'fsto-paused';

    public static function enabled(): bool
    {
        return filled(config('app.fsto_key'));
    }

    /**
     * Take one search from the shared allowance. False means don't send it.
     */
    public static function claimSearch(): bool
    {
        if (! Cache::has(self::PAUSED) && RateLimiter::attempt(self::LIMITER, self::SEARCHES_PER_MINUTE, fn () => true)) {
            return true;
        }

        self::logRateLimit('Our own allowance is used up');

        return false;
    }

    /**
     * Send a search for free airport sceneries, on a plain or pooled request.
     */
    public static function sendSearch(PendingRequest $request, array $filters, int $page = 1, int $timeout = 5)
    {
        return self::authorize($request)->timeout($timeout)->get(self::SEARCH_URL, $filters + [
            'category' => 'airports',
            'subcategory' => implode(',', self::SUBCATEGORIES),
            'pricing' => 'free',
            'per_page' => self::PER_PAGE,
            'page' => $page,
        ]);
    }

    /**
     * The addons and page count of a search response, or null if it failed.
     *
     * @return array{addons: list<array>, pages: int}|null
     */
    public static function readSearch(mixed $response): ?array
    {
        if ($response instanceof Response && $response->successful() && is_array($response->json('data'))) {
            return [
                'addons' => array_values(array_filter($response->json('data'), 'is_array')),
                'pages' => (int) $response->json('meta.total_pages', 1),
            ];
        }

        if ($response instanceof Response && $response->status() === 429) {
            self::pause($response);
        } else {
            Log::warning('flightsim.to search failed', ['status' => $response instanceof Response ? $response->status() : 'unreachable']);
        }

        return null;
    }

    /**
     * Follow a search from $fromPage to its last page. Not complete when a page failed or $maxPages cut it short.
     *
     * @return array{addons: list<array>, complete: bool}
     */
    public static function searchPages(array $filters, int $fromPage = 1, int $maxPages = PHP_INT_MAX, bool $wait = false, int $timeout = 5): array
    {
        $addons = [];

        for ($page = $fromPage, $pages = $fromPage; $page <= $pages; $page++) {
            if ($page > $maxPages || ! ($wait ? self::waitForSearch() : self::claimSearch())) {
                return ['addons' => $addons, 'complete' => false];
            }

            try {
                $result = self::readSearch(self::sendSearch(Http::createPendingRequest(), $filters, $page, $timeout));
            } catch (ConnectionException) {
                $result = self::readSearch(null);
            }
            if ($result === null) {
                return ['addons' => $addons, 'complete' => false];
            }

            array_push($addons, ...$result['addons']);
            $pages = $result['pages'];
        }

        return ['addons' => $addons, 'complete' => true];
    }

    /**
     * What the API says about one addon: 'free', 'paid', 'gone', 'limited', or 'unknown' for anything unclear.
     */
    public static function addonState(int $addonId): string
    {
        try {
            $response = self::authorize(Http::createPendingRequest())->timeout(10)->get(self::ADDON_URL . $addonId);
        } catch (ConnectionException) {
            return 'unknown';
        }

        if ($response->status() === 429) {
            self::logRateLimit('flightsim.to answered 429 to an addon lookup');

            return 'limited';
        }

        // Rows are deleted on this, so a 404 must be the API's own answer and not a moved endpoint's error page
        if ($response->status() === 404) {
            return str_contains(strtolower((string) $response->json('error')), 'not found') ? 'gone' : 'unknown';
        }

        if (! $response->successful() || (int) $response->json('id') !== $addonId || ! is_bool($response->json('is_payware'))) {
            return 'unknown';
        }

        return $response->json('is_payware') ? 'paid' : 'free';
    }

    private static function authorize(PendingRequest $request): PendingRequest
    {
        return $request->withToken(config('app.fsto_key'))->withUserAgent('Where2Fly')->acceptJson();
    }

    /**
     * For commands: visitors may have used this minute's allowance, so give it two more.
     */
    private static function waitForSearch(): bool
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if ($attempt > 0) {
                Sleep::for(30)->seconds();
            }
            if (self::claimSearch()) {
                return true;
            }
        }

        return false;
    }

    private static function pause(Response $response): void
    {
        $seconds = min(max((int) $response->header('Retry-After'), 1), 300);
        Cache::put(self::PAUSED, true, $seconds);
        self::logRateLimit('flightsim.to answered 429', ['retry_after' => $seconds]);
    }

    /**
     * Once a minute at most: a busy minute would otherwise log every airport opened.
     */
    private static function logRateLimit(string $reason, array $context = []): void
    {
        if (Cache::add('fsto-limit-logged', true, 60)) {
            Log::warning('flightsim.to rate limit reached: ' . $reason, $context);
        }
    }
}
