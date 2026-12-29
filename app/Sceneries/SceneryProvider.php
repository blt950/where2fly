<?php

namespace App\Sceneries;

use Illuminate\Http\Client\PendingRequest;

/**
 * A site we get sceneries from. Listed in config/sceneries.php; one with a catalogue we copy
 * also implements SyncsCatalogue.
 */
interface SceneryProvider
{
    /**
     * Its value in sceneries.source. Changing it orphans the stored rows.
     */
    public function source(): string;

    public function enabled(): bool;

    /**
     * The simulators it covers, by shortened name. Rows for any other are never touched.
     *
     * @return list<string>
     */
    public function simulators(): array;

    /**
     * What its links look like, with its own id as the only group, or null if they don't tell.
     * A regular expression without delimiters, which tells that two links are to the same scenery.
     */
    public function linkPattern(): ?string;

    /**
     * Seconds before the same airport is looked up again. 0 asks every time, for live prices.
     */
    public function lookupInterval(): int;

    /**
     * Whether it can be asked about this airport now. True takes one request from its allowance.
     */
    public function claimLookup(string $icao): bool;

    /**
     * Send the request for an airport's sceneries, on a plain or pooled request.
     */
    public function sendLookup(PendingRequest $request, string $icao, int $page = 1): mixed;

    /**
     * What a lookup found, or null if it failed. A pool hands over an exception for an unreachable host.
     */
    public function readLookup(mixed $response): ?SceneryPage;
}
