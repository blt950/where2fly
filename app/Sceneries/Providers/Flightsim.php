<?php

namespace App\Sceneries\Providers;

use App\Sceneries\AddonState;
use App\Sceneries\ProviderUnavailable;
use App\Sceneries\SceneryItem;
use App\Sceneries\SceneryPage;
use App\Sceneries\SyncsCatalogue;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;

/**
 * Free sceneries from flightsim.to's Partner API (https://flightsim.to/api/v1/docs).
 */
class Flightsim implements SyncsCatalogue
{
    public const SEARCH_URL = 'https://flightsim.to/api/v1/addon/search';

    public const ADDON_URL = 'https://flightsim.to/api/v1/addon/';

    // Helipads, static aircraft and ground handling share the category but aren't airport sceneries
    private const SUBCATEGORIES = [
        'airports', 'regional-airports', 'general-aviation-airports', 'bush-strips', 'small-island-airports',
        'mountain-airports', 'remote-airstrips', 'seaplane-bases', 'military-airbases',
    ];

    // Titles of mods to a scenery, often a paid one, rather than sceneries of their own.
    // Regular expressions for whole words ("dispatch" isn't a patch), where a space also matches a hyphen
    private const EXCLUDED_TITLES = [
        'patch(es)?', 'workarounds?', 'performance', 'fly ?tampa', '\w*removals?',
        'light(s|ing)? (enhancement|improvement)s?', '(lights?|lightn?ing) mods?', 'apron light(s|ing)?', 'brighter leds?',
        'enhancements? mods?', 'parking enhancements?', 'aerosoft mods?', 'gse additions?', 'ground textures?',
        '(temporary|trees?|taxiway building|controls?|logos?) fix(es)?', 'aircraft hangars?', 'schiphol radars?',
    ];

    private const SIMULATORS = ['msfs2020' => 'MSFS2020', 'msfs2024' => 'MSFS2024'];

    // The API's maximum
    private const PER_PAGE = 50;

    // flightsim.to allows 60 for the whole app, every visitor together
    public const SEARCHES_PER_MINUTE = 50;

    private const LIMITER = 'fsto-search';

    private const PAUSED = 'fsto-paused';

    public function source(): string
    {
        return 'flightsim.to';
    }

    public function enabled(): bool
    {
        return filled(config('app.fsto_key'));
    }

    public function simulators(): array
    {
        return array_values(self::SIMULATORS);
    }

    public function linkPattern(): string
    {
        // /file/ is the legacy path. Paid ones live under /product/ and have no id
        return 'flightsim[.]to/(?:addon|file)/([0-9]+)';
    }

    public function lookupInterval(): int
    {
        return 86400;
    }

    public function claimLookup(string $icao): bool
    {
        // OurAirports' own idents (US-4027) are unknown to flightsim.to
        return ! preg_match('/^[A-Z]{2}-\d+$/', $icao) && $this->claimSearch();
    }

    /**
     * The free text search: it covers the ICAO field, which many creators leave empty, plus title and keywords.
     */
    public function sendLookup(PendingRequest $request, string $icao, int $page = 1): mixed
    {
        return $this->sendSearch($request->timeout(5), ['q' => $icao], $page);
    }

    public function readLookup(mixed $response): ?SceneryPage
    {
        if ($response instanceof Response && $response->successful() && is_array($response->json('data'))) {
            $items = array_map($this->item(...), array_filter($response->json('data'), 'is_array'));

            return new SceneryPage(array_values(array_filter($items)), (int) $response->json('meta.total_pages', 1));
        }

        if ($response instanceof Response && $response->status() === 429) {
            $this->pause($response);
        } else {
            Log::warning('flightsim.to search failed', ['status' => $response instanceof Response ? $response->status() : 'unreachable']);
        }

        return null;
    }

    public function updatedSince(int $days): iterable
    {
        for ($page = 1, $pages = 1; $page <= $pages; $page++) {
            if (! $this->waitForSearch()) {
                throw new ProviderUnavailable("no allowance left for page $page");
            }

            try {
                $response = $this->sendSearch(Http::timeout(20), ['updated' => $days, 'sort' => 'updated'], $page);
            } catch (ConnectionException) {
                $response = null;
            }

            $result = $this->readLookup($response) ?? throw new ProviderUnavailable("page $page of $pages failed");
            $pages = $result->pages;

            yield $result;
        }
    }

    public function state(string $reference): AddonState
    {
        // The lookup allows 120 a minute
        Sleep::for(550)->milliseconds();

        try {
            $response = $this->authorize(Http::timeout(10))->get(self::ADDON_URL . $reference);
        } catch (ConnectionException) {
            return AddonState::Unknown;
        }

        if ($response->status() === 429) {
            $this->logRateLimit('flightsim.to answered 429 to an addon lookup');

            return AddonState::Limited;
        }

        // Rows are deleted on this, so a 404 must be the API's own answer and not a moved endpoint's error page
        if ($response->status() === 404) {
            return str_contains(strtolower((string) $response->json('error')), 'not found') ? AddonState::Gone : AddonState::Unknown;
        }

        if (! $response->successful() || (string) $response->json('id') !== $reference || ! is_bool($response->json('is_payware'))) {
            return AddonState::Unknown;
        }

        if ($response->json('is_payware')) {
            return AddonState::Paid;
        }

        return $this->isExcluded((string) $response->json('title')) ? AddonState::Excluded : AddonState::Listed;
    }

    private function item(array $addon): ?SceneryItem
    {
        if (! is_numeric($addon['id'] ?? null) || empty($addon['link'])) {
            return null;
        }

        [$latitude, $longitude] = $this->coordinates((string) ($addon['coordinates'] ?? ''));
        $simulators = array_values(array_intersect_key(self::SIMULATORS, array_flip(array_filter((array) ($addon['simulator'] ?? []), 'is_string'))));

        return new SceneryItem(
            reference: (string) (int) $addon['id'],
            developer: mb_substr(trim((string) ($addon['author']['name'] ?? '')), 0, 255),
            // Any slug resolves on flightsim.to, so truncating to the column width keeps the link working
            link: mb_substr((string) $addon['link'], 0, 255),
            payware: false,
            simulators: $simulators ?: null,
            title: (string) ($addon['title'] ?? ''),
            icao: (string) ($addon['icao'] ?? ''),
            latitude: $latitude,
            longitude: $longitude,
            excluded: $this->isExcluded((string) ($addon['title'] ?? '')),
        );
    }

    private function isExcluded(string $title): bool
    {
        $words = str_replace([' ?', ' '], ['[\s-]*', '[\s-]+'], implode('|', self::EXCLUDED_TITLES));

        return (bool) preg_match("~\b($words)\b~i", $title);
    }

    /**
     * Creators type these in themselves: mostly "48.35, 11.78", sometimes 48°21'14.1"N 11°47'9.9"E.
     *
     * @return array{0: ?float, 1: ?float}
     */
    private function coordinates(string $text): array
    {
        $degrees = '(\d+)°\s*(\d+)[\'′]\s*([\d.]+)["″]?\s*';
        if (preg_match('~^\s*(-?[\d.]+)\s*,\s*(-?[\d.]+)\s*$~', $text, $match) && is_numeric($match[1]) && is_numeric($match[2])) {
            [$latitude, $longitude] = [(float) $match[1], (float) $match[2]];
        } elseif (preg_match('~^\s*' . $degrees . '([NS])[\s,]*' . $degrees . '([EW])~u', $text, $match)) {
            $latitude = ($match[1] + $match[2] / 60 + (float) $match[3] / 3600) * ($match[4] === 'S' ? -1 : 1);
            $longitude = ($match[5] + $match[6] / 60 + (float) $match[7] / 3600) * ($match[8] === 'W' ? -1 : 1);
        } else {
            return [null, null];
        }

        return abs($latitude) <= 90 && abs($longitude) <= 180 ? [$latitude, $longitude] : [null, null];
    }

    private function sendSearch(PendingRequest $request, array $filters, int $page): mixed
    {
        return $this->authorize($request)->get(self::SEARCH_URL, $filters + [
            'category' => 'airports',
            'subcategory' => implode(',', self::SUBCATEGORIES),
            'pricing' => 'free',
            'per_page' => self::PER_PAGE,
            'page' => $page,
        ]);
    }

    private function authorize(PendingRequest $request): PendingRequest
    {
        return $request->withToken(config('app.fsto_key'))->withUserAgent('Where2Fly')->acceptJson();
    }

    /**
     * Take one search from the shared allowance. False means don't send it.
     */
    private function claimSearch(): bool
    {
        if (! Cache::has(self::PAUSED) && RateLimiter::attempt(self::LIMITER, self::SEARCHES_PER_MINUTE, fn () => true)) {
            return true;
        }

        $this->logRateLimit('Our own allowance is used up');

        return false;
    }

    /**
     * For commands: visitors may have used this minute's allowance, so give it two more.
     */
    private function waitForSearch(): bool
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if ($attempt > 0) {
                Sleep::for(30)->seconds();
            }
            if ($this->claimSearch()) {
                return true;
            }
        }

        return false;
    }

    private function pause(Response $response): void
    {
        $seconds = min(max((int) $response->header('Retry-After'), 1), 300);
        Cache::put(self::PAUSED, true, $seconds);
        $this->logRateLimit('flightsim.to answered 429', ['retry_after' => $seconds]);
    }

    /**
     * Once a minute at most: a busy minute would otherwise log every airport opened.
     */
    private function logRateLimit(string $reason, array $context = []): void
    {
        if (Cache::add('fsto-limit-logged', true, 60)) {
            Log::warning('flightsim.to rate limit reached: ' . $reason, $context);
        }
    }
}
