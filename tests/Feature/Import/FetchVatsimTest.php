<?php

namespace Tests\Feature\Import;

use App\Models\Airport;
use App\Models\AirportScore;
use Illuminate\Support\Facades\Http;

/**
 * fetch:vatsim truncates, which ends the test's transaction: every test here makes the next one
 * migrate again. Keep them few.
 */
class FetchVatsimTest extends ImportTestCase
{
    public function test_controllers_events_and_traffic_are_scored(): void
    {
        $kept = [$this->seedScore('EGLL', AirportScore::SOURCE_METAR), $this->seedScore('EGLL', AirportScore::SOURCE_BOOKING, 'VATSIM_ATC')];
        $old = [$this->seedScore('EGLL', AirportScore::SOURCE_EVENT, 'VATSIM_EVENT'), $this->seedScore('EHAM', AirportScore::SOURCE_LOGON_ESTIMATE, 'VATSIM_ATC')];

        $this->fetch(
            controllers: [
                $this->controller('EGLL_TWR', 4, 30),
                $this->controller('EGLL_N_TWR', 4, 90),
                $this->controller('EGLL_GND', 3, 10),
                $this->controller('JFK_APP', 5, 180),
                $this->controller('EHAM_OBS', 0, 10),
                $this->controller('EDDF_CTR', 6, 10),
            ],
            pilots: [...$this->pilotsAt('LFPG', 10), ...$this->pilotsAt('EDDF', 9), ['latitude' => null, 'longitude' => null]],
            events: [
                $this->event('Running', -1, 2, ['EDDM', 'ZZZZ']),
                $this->event('Tomorrow', 24, 27, ['EDDS']),
                $this->event('Over', -5, -1, ['EDDB']),
            ],
        );

        // Live: one row per airport, a facility once with its earliest logon
        $live = $this->scores('EGLL', AirportScore::SOURCE_VATSIM)->sole();
        $this->assertSame('VATSIM_ATC', $live->reason);
        $this->assertSame(['TWR', 'GND'], collect($live->data['stations'])->sortBy('facility', descending: true)->pluck('facility')->all());
        $tower = collect($live->data['stations'])->firstWhere('facility', 'TWR');
        $this->assertTrue(now()->subMinutes(90)->equalTo($tower['logon_time']));

        // Predicted: each controller stays until two hours after logging on
        $estimates = $this->scores('EGLL', AirportScore::SOURCE_LOGON_ESTIMATE)->keyBy(fn ($score) => $score->data['position']);
        $this->assertCount(3, $estimates);
        $this->assertTrue($estimates['EGLL_TWR']->valid_to->equalTo(now()->addMinutes(90)));

        $this->assertCount(1, $this->scores('KJFK', AirportScore::SOURCE_VATSIM));
        $this->assertCount(0, $this->scores('EHAM', AirportScore::SOURCE_VATSIM));

        $popular = $this->scores('LFPG', AirportScore::SOURCE_VATSIM)->sole();
        $this->assertSame(['VATSIM_POPULAR', 10], [$popular->reason, $popular->data['movements']]);
        $this->assertCount(0, $this->scores('EDDF', AirportScore::SOURCE_VATSIM));

        $this->assertSame('Running', $this->scores('EDDM', AirportScore::SOURCE_EVENT)->sole()->data['event']);
        $this->assertTrue($this->scores('EDDS', AirportScore::SOURCE_EVENT)->sole()->valid_from->equalTo(now()->addHours(24)));
        $this->assertCount(0, $this->scores('EDDB', AirportScore::SOURCE_EVENT));

        array_map($this->assertModelExists(...), $kept);
        array_map($this->assertModelMissing(...), $old);
    }

    private function fetch(array $controllers, array $pilots, array $events): void
    {
        // An airport needs a METAR to be scored, and the seeded JFK has none
        $this->airports['KJFK']->metar()->create(['last_update' => now(), 'metar' => '18003KT 10SM', 'wind_direction' => 180, 'wind_speed' => 3, 'wind_gusts' => 0, 'temperature' => 10]);

        Http::fake([
            'my.vatsim.net/*' => Http::response(['data' => $events]),
            'data.vatsim.net/*' => Http::response(['pilots' => $pilots, 'controllers' => $controllers]),
        ]);

        $this->artisan('fetch:vatsim')->assertSuccessful();
    }

    private function controller(string $callsign, int $facility, int $minutesOnline): array
    {
        return ['callsign' => $callsign, 'facility' => $facility, 'logon_time' => now()->subMinutes($minutesOnline)->toIso8601ZuluString()];
    }

    private function event(string $name, int $startHours, int $endHours, array $icaos): array
    {
        return [
            'name' => $name,
            'airports' => array_map(fn (string $icao) => ['icao' => $icao], $icaos),
            'start_time' => now()->addHours($startHours)->toIso8601ZuluString(),
            'end_time' => now()->addHours($endHours)->toIso8601ZuluString(),
        ];
    }

    private function pilotsAt(string $icao, int $count): array
    {
        $airport = Airport::where('icao', $icao)->first();

        // The last one is out of the 5 nm that count, though inside the box checked first
        return [
            ...array_fill(0, $count, ['latitude' => (float) $airport->latitude_deg, 'longitude' => (float) $airport->longitude_deg]),
            ['latitude' => $airport->latitude_deg + 0.095, 'longitude' => (float) $airport->longitude_deg],
        ];
    }
}
