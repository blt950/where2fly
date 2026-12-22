<?php

namespace Tests\Feature\Import;

use App\Models\Airport;
use App\Models\AirportScore;
use App\Models\Metar;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class FetchMetarsTest extends ImportTestCase
{
    public function test_the_newest_observation_of_a_station_is_stored(): void
    {
        $this->fetch(
            $this->metar('EGLL', 'METAR EGLL 041120Z 24010KT 9999 15/09 Q1013', now()->subMinutes(30)),
            $this->metar('EGLL', 'SPECI EGLL 041140Z 24012KT 9999 16/09 Q1013', now()->subMinutes(10), temp: '15.6'),
            $this->metar('EGLL', 'METAR EGLL 041050Z 24008KT 9999 14/09 Q1013', now()->subMinutes(50)),
        );

        $metar = Metar::where('airport_id', $this->airportId('EGLL'))->sole();
        $this->assertSame('041140Z 24012KT 9999 16/09 Q1013', $metar->metar);
        $this->assertSame(16, $metar->temperature);
        $this->assertTrue($metar->last_update->equalTo(now()->subMinutes(10)));
    }

    public function test_an_observation_without_temperature_or_airport_is_skipped(): void
    {
        $before = Metar::where('airport_id', $this->airportId('EGLL'))->value('metar');

        $this->fetch(
            $this->metar('EGLL', 'METAR EGLL 041120Z 24010KT 9999 Q1013', temp: null),
            $this->metar('ZZZZ', 'METAR ZZZZ 041120Z 24010KT 9999 15/09 Q1013'),
        );

        $this->assertSame($before, Metar::where('airport_id', $this->airportId('EGLL'))->value('metar'));
    }

    public static function weatherProvider(): array
    {
        // The seeded runway is 18/36, so wind from 270 is all crosswind
        return [
            'nothing going on' => ['18010KT 9999', 180, 10, 0, []],
            'wind just below the limit' => ['18014KT 9999', 180, 14, 0, []],
            'windy along the runway' => ['18015KT 9999', 180, 15, 0, ['METAR_WINDY']],
            'windy across the runway' => ['27015KT 9999', 270, 15, 0, ['METAR_WINDY', 'METAR_CROSSWIND']],
            'crosswind too light to count' => ['27014KT 9999', 270, 14, 0, []],
            'strong wind with little crosswind' => ['20030KT 9999', 200, 30, 0, ['METAR_WINDY']],
            'gusts' => ['18010G25KT 9999', 180, 10, 25, ['METAR_GUSTS']],
            'visibility at the limit' => ['18003KT 5000', 180, 3, 0, []],
            'visibility below the limit' => ['18003KT 4900', 180, 3, 0, ['METAR_SIGHT']],
            'RVR at the limit' => ['18003KT 9999 R18/0700N', 180, 3, 0, ['METAR_RVR']],
            'RVR at the other end' => ['18003KT 9999 R36/0400', 180, 3, 0, ['METAR_RVR']],
            'RVR above the limit' => ['18003KT 9999 R18/0800N', 180, 3, 0, []],
            'RVR of a runway the airport does not have' => ['18003KT 9999 R09/0300N', 180, 3, 0, []],
            'low ceiling' => ['18003KT 9999 OVC003', 180, 3, 0, ['METAR_CEILING']],
            'ceiling above the limit' => ['18003KT 9999 OVC004', 180, 3, 0, []],
            'fog' => ['18003KT 9999 FG', 180, 3, 0, ['METAR_FOGGY']],
            'heavy rain' => ['18003KT 9999 +RA', 180, 3, 0, ['METAR_HEAVY_RAIN']],
            'heavy snow' => ['18003KT 9999 +SN', 180, 3, 0, ['METAR_HEAVY_SNOW']],
            'thunderstorm' => ['18003KT 9999 TS', 180, 3, 0, ['METAR_THUNDERSTORM']],
            'weather in the remarks only' => ['18003KT 9999 Q1013 RMK TS', 180, 3, 0, []],
        ];
    }

    #[DataProvider('weatherProvider')]
    public function test_the_weather_is_scored(string $weather, int $direction, int $speed, int $gusts, array $reasons): void
    {
        $this->fetch($this->metar('EGLL', "METAR EGLL 041120Z {$weather} 15/09", null, $direction, $speed, $gusts));

        $scores = $this->scores('EGLL', AirportScore::SOURCE_METAR);
        $this->assertEqualsCanonicalizing($reasons, $scores->pluck('reason')->all());

        foreach ($scores as $score) {
            $this->assertEquals(1, $score->score);
            $this->assertTrue($score->valid_from->equalTo(now()));
            $this->assertTrue($score->valid_to->equalTo(now()->addHour()));
        }
    }

    public function test_crosswind_is_measured_against_a_parallel_runway_without_a_heading(): void
    {
        foreach (['EGLL', 'EHAM'] as $icao) {
            $this->airports[$icao]->runways()->update(['le_ident' => '09L', 'le_heading' => null, 'he_ident' => '27R', 'he_heading' => null]);
        }

        $this->fetch(
            $this->metar('EGLL', 'METAR EGLL 041120Z 09020KT 9999 15/09', null, 90, 20),
            $this->metar('EHAM', 'METAR EHAM 041120Z 18020KT 9999 15/09', null, 180, 20),
        );

        $this->assertSame(['METAR_WINDY'], $this->scores('EGLL', AirportScore::SOURCE_METAR)->pluck('reason')->all());
        $this->assertSame(['METAR_WINDY', 'METAR_CROSSWIND'], $this->scores('EHAM', AirportScore::SOURCE_METAR)->pluck('reason')->all());
    }

    public function test_an_observation_older_than_an_hour_scores_nothing(): void
    {
        $this->fetch($this->metar('EGLL', 'METAR EGLL 041120Z 18030KT 9999 15/09', now()->subMinutes(61), 180, 30));

        $this->assertCount(0, $this->scores('EGLL', AirportScore::SOURCE_METAR));
    }

    public function test_closed_runways_and_airports_score_nothing(): void
    {
        $this->airports['EGLL']->runways()->update(['closed' => true]);
        Airport::where('icao', 'EHAM')->update(['type' => 'closed']);

        $this->fetch(
            $this->metar('EGLL', 'METAR EGLL 041120Z 27020KT 9999 R18/0300N 15/09', null, 270, 20),
            $this->metar('EHAM', 'METAR EHAM 041120Z 27020KT 9999 15/09', null, 270, 20),
        );

        $this->assertSame(['METAR_WINDY'], $this->scores('EGLL', AirportScore::SOURCE_METAR)->pluck('reason')->all());
        $this->assertCount(0, $this->scores('EHAM', AirportScore::SOURCE_METAR));
    }

    public function test_only_the_metar_scores_are_rebuilt(): void
    {
        $others = collect([AirportScore::SOURCE_TAF, AirportScore::SOURCE_VATSIM, AirportScore::SOURCE_EVENT, AirportScore::SOURCE_BOOKING, AirportScore::SOURCE_LOGON_ESTIMATE])
            ->map(fn (string $source) => $this->seedScore('EGLL', $source)->id);
        $old = $this->seedScore('EGLL', AirportScore::SOURCE_METAR);

        $this->fetch($this->metar('EGLL', 'METAR EGLL 041120Z 18003KT 9999 15/09'));

        $this->assertModelMissing($old);
        $this->assertSame(5, AirportScore::whereIn('id', $others)->count());
    }

    private function fetch(string ...$nodes): void
    {
        Http::fake(['aviationweather.gov/*' => Http::response(self::gzXml(implode('', $nodes)))]);

        $this->artisan('fetch:metars')->assertSuccessful();
    }

    private function metar(string $icao, string $raw, ?Carbon $observed = null, int $direction = 240, int $speed = 10, int $gusts = 0, ?string $temp = '15.0'): string
    {
        return "<METAR><raw_text>{$raw}</raw_text><station_id>{$icao}</station_id>"
            . '<observation_time>' . ($observed ?? now())->toIso8601ZuluString() . '</observation_time>'
            . ($temp === null ? '' : "<temp_c>{$temp}</temp_c>")
            . "<wind_dir_degrees>{$direction}</wind_dir_degrees><wind_speed_kt>{$speed}</wind_speed_kt>"
            . ($gusts ? "<wind_gust_kt>{$gusts}</wind_gust_kt>" : '')
            . '</METAR>';
    }
}
