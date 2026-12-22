<?php

namespace Tests\Feature\Import;

use App\Exceptions\WeatherCacheUnavailableException;
use App\Models\AirportScore;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

class UpdateDataTest extends ImportTestCase
{
    /** Intended: carrying on after a failed download breaks what comes after it */
    public function test_a_failed_download_stops_the_update_and_keeps_the_scores(): void
    {
        Http::fake(['aviationweather.gov/*' => Http::response('', 503)]);
        $scores = AirportScore::count();

        try {
            $this->artisan('update:data')->run();
            $this->fail('The update went on after a failed download');
        } catch (RequestException) {
            Http::assertSentCount(3);
            Http::assertNotSent(fn (Request $request) => ! str_contains($request->url(), 'metars.cache.xml.gz'));
            $this->assertSame($scores, AirportScore::count());
        }
    }

    /** A download that worked but holds nothing usable is reported, and only that step is skipped */
    public function test_an_unusable_weather_file_skips_only_the_weather(): void
    {
        Exceptions::fake();
        Http::fake([
            'aviationweather.gov/*' => Http::response(gzencode('<html>Maintenance</html>')),
            'atc-bookings.vatsim.net/*' => Http::response([]),
        ]);
        // Stands in for the real one, whose truncates would make the next test migrate again
        $vatsimRuns = 0;
        Artisan::command('fetch:vatsim', function () use (&$vatsimRuns) {
            $vatsimRuns++;
        });
        $weather = AirportScore::where('source', AirportScore::SOURCE_METAR)->count();

        $this->artisan('update:data')->assertSuccessful();

        $this->assertSame(1, $vatsimRuns);
        Exceptions::assertReportedCount(2);
        Exceptions::assertReported(WeatherCacheUnavailableException::class);
        $this->assertSame($weather, AirportScore::where('source', AirportScore::SOURCE_METAR)->count());
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'atc-bookings'));
    }
}
