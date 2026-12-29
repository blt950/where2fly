<?php

namespace App\Sceneries;

/**
 * A provider whose catalogue we keep a copy of: its items say which airport they are for, and
 * decide which of our rows for them exist. Any other only answers for the airport it was asked about.
 */
interface SyncsCatalogue extends SceneryProvider
{
    /**
     * Everything released or updated within this many days, a page at a time.
     *
     * @return iterable<SceneryPage>
     *
     * @throws ProviderUnavailable when not every page could be fetched
     */
    public function updatedSince(int $days): iterable;

    /**
     * What became of one stored addon. Called in a loop, so it keeps to the provider's rate limit itself.
     */
    public function state(string $reference): AddonState;
}
