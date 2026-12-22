<?php

namespace Tests\Feature\Import;

use App\Models\Airport;
use App\Models\AirportScore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

abstract class ImportTestCase extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        // The downloads get a storage of their own, away from a real import in this checkout
        $this->storage = sys_get_temp_dir() . '/where2fly-import-' . uniqid();
        $this->app->useStoragePath($this->storage);

        Http::preventStrayRequests();
        Sleep::fake();
        $this->freezeSecond();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    protected function airportId(string $icao): int
    {
        return Airport::where('icao', $icao)->value('id');
    }

    /** @return Collection<int, AirportScore> */
    protected function scores(string $icao, string $source): Collection
    {
        return AirportScore::where('airport_id', $this->airportId($icao))->where('source', $source)->orderBy('id')->get();
    }

    protected function seedScore(string $icao, string $source, string $reason = 'METAR_WINDY'): AirportScore
    {
        return AirportScore::create([
            'airport_id' => $this->airportId($icao), 'reason' => $reason, 'score' => 1, 'source' => $source,
            'valid_from' => now()->subHour(), 'valid_to' => now()->addHours(3),
        ]);
    }

    protected static function gzXml(string $nodes): string
    {
        return gzencode("<response><data>{$nodes}</data></response>");
    }
}
