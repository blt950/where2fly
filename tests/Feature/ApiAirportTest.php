<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\AirportScore;
use App\Models\ApiKey;
use App\Models\NotableAirport;
use App\Models\NotableAirportTag;
use App\Models\Runway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use MatanYadaev\EloquentSpatial\Enums\Srid;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

class ApiAirportTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::now()->startOfMinute());

        $this->token = ApiKey::create([
            'key' => 'efbx-test-' . uniqid(),
            'name' => 'EFBX test',
            'ip_address' => '*',
            'disabled' => false,
        ])->key;
    }

    private function api(string $uri)
    {
        return $this->withToken($this->token)->getJson($uri);
    }

    private function makeAirport(string $icao, string $name, string $type = 'small_airport'): Airport
    {
        return Airport::create([
            'icao' => $icao,
            'local_code' => $icao,
            'name' => $name,
            'type' => $type,
            'latitude_deg' => 10,
            'longitude_deg' => 10,
            'continent' => 'EU',
            'iso_country' => 'NO',
            'iso_region' => 'NO-46',
            'municipality' => 'Test',
            'elevation_ft' => 100,
            'scheduled_service' => 'no',
            'w2f_has_open_runway' => true,
            'w2f_airforcebase' => false,
            'coordinates' => new Point(10, 10, Srid::WGS84->value),
        ]);
    }

    // -------------------------------------------------------------------------
    // GET /api/airports/{icao}
    // -------------------------------------------------------------------------

    public function test_airport_detail_lists_only_usable_runways_and_no_private_data(): void
    {
        $jfk = $this->airports['KJFK'];
        $base = ['airport_id' => $jfk->id, 'airport_ident' => 'KJFK', 'width_ft' => 150, 'surface' => 'ASP', 'lighted' => true, 'closed' => false];
        Runway::create([...$base, 'le_ident' => '04L', 'he_ident' => '22R', 'length_ft' => 12000, 'closed' => true]);
        Runway::create([...$base, 'le_ident' => 'H1', 'he_ident' => '', 'length_ft' => 100]);
        Runway::create([...$base, 'le_ident' => '13L', 'he_ident' => '31R', 'length_ft' => null]);

        $response = $this->api('/api/airports/KJFK');

        $response->assertStatus(200)
            ->assertJsonPath('data.icao', 'KJFK')
            ->assertJsonPath('data.type', 'large_airport')
            ->assertJsonPath('data.notable', null)
            ->assertJsonPath('data.runways', [[
                'leIdent' => '18', 'heIdent' => '36', 'lengthFt' => 9000, 'widthFt' => 150, 'surface' => 'ASP', 'lighted' => true,
            ]]);

        $this->assertEqualsWithDelta(40.6398, $response->json('data.lat'), 0.001);
        $this->assertArrayNotHasKey('airlines', $response->json('data'));
        $this->assertArrayNotHasKey('lists', $response->json('data'));
        $this->assertArrayNotHasKey('airlines', $response->json());
        $this->assertArrayNotHasKey('lists', $response->json());
    }

    public function test_airport_detail_includes_notable_info(): void
    {
        $jfk = $this->airports['KJFK'];
        NotableAirport::create(['airport_id' => $jfk->id, 'description' => 'Busy', 'source_url' => 'https://example.com/jfk']);
        NotableAirportTag::create(['airport_id' => $jfk->id, 'category' => 2]);

        $this->api('/api/airports/KJFK')
            ->assertStatus(200)
            ->assertJsonPath('data.notable.description', 'Busy')
            ->assertJsonPath('data.notable.source', 'https://example.com/jfk')
            ->assertJsonPath('data.notable.tags.0.name', 'Coastal');
    }

    public function test_airport_detail_looks_up_local_code_case_insensitively(): void
    {
        $this->airports['KJFK']->update(['local_code' => 'JFK']);

        $this->api('/api/airports/jfk')->assertStatus(200)->assertJsonPath('data.icao', 'KJFK');
        $this->api('/api/airports/kjfk')->assertStatus(200)->assertJsonPath('data.icao', 'KJFK');
    }

    public function test_airport_detail_prefers_the_icao_match_over_another_airports_local_code(): void
    {
        $this->makeAirport('XQLC', 'Local Code Strip')->update(['local_code' => 'KJFK']);

        $this->api('/api/airports/KJFK')->assertStatus(200)->assertJsonPath('data.icao', 'KJFK');
    }

    public function test_airport_detail_returns_json_404_for_unknown_airport(): void
    {
        $this->api('/api/airports/ZZZZ')->assertStatus(404)->assertJsonPath('message', 'Airport not found');
    }

    public function test_airport_detail_requires_a_key(): void
    {
        $this->getJson('/api/airports/KJFK')->assertStatus(401);
    }

    public function test_airport_detail_windows_scores_at_now(): void
    {
        $jfk = $this->airports['KJFK'];
        AirportScore::create(['airport_id' => $jfk->id, 'reason' => 'METAR_WINDY', 'source' => 'taf', 'score' => 1, 'valid_from' => now()->addHours(5), 'valid_to' => now()->addHours(8)]);

        $reasons = collect($this->api('/api/airports/KJFK')->json('data.scoreIcons'))->pluck('reason');

        $this->assertNotContains('METAR_WINDY', $reasons);
    }

    public function test_atc_score_icon_has_facilities_and_sections(): void
    {
        $jfk = $this->airports['KJFK'];
        $row = ['airport_id' => $jfk->id, 'reason' => 'VATSIM_ATC', 'score' => 1];
        AirportScore::create([...$row, 'source' => 'vatsim', 'valid_from' => now()->subHour(), 'valid_to' => now()->addHour(), 'data' => ['stations' => [
            ['facility' => 'TWR', 'logon_time' => now()->subMinutes(80)->toIso8601String()],
        ]]]);
        AirportScore::create([...$row, 'source' => 'booking', 'valid_from' => now()->addMinutes(30), 'valid_to' => now()->addHours(2), 'data' => ['facility' => 'APP', 'callsign' => 'KJFK_APP']]);

        $icons = collect($this->api('/api/airports/KJFK')->assertStatus(200)->json('data.scoreIcons'));

        $this->assertCount(1, $icons->where('reason', 'VATSIM_ATC'));
        $this->assertSame([
            'reason' => 'VATSIM_ATC',
            'icon' => 'fa-tower-control',
            'label' => 'VATSIM ATC',
            'uncertain' => false,
            'probability' => null,
            'tempo' => false,
            'facilities' => ['TWR', 'APP'],
            'sections' => [
                ['title' => null, 'lines' => ['VATSIM ATC']],
                ['title' => 'Online', 'lines' => ['TWR online for 1h 20m']],
                ['title' => 'Bookings', 'lines' => ['APP ' . now()->addMinutes(30)->format('H:i\z') . ' - ' . now()->addHours(2)->format('H:i\z')]],
            ],
            'highlighted' => false,
        ], $icons->firstWhere('reason', 'VATSIM_ATC'));
    }

    public function test_uncertain_forecast_score_icon(): void
    {
        $jfk = $this->airports['KJFK'];
        AirportScore::create(['airport_id' => $jfk->id, 'reason' => 'METAR_GUSTS', 'source' => 'taf', 'score' => 0.3, 'valid_from' => now()->subHour(), 'valid_to' => now()->addHour(), 'data' => ['probability' => 30]]);

        $icon = collect($this->api('/api/airports/KJFK')->json('data.scoreIcons'))->firstWhere('reason', 'METAR_GUSTS');

        $this->assertTrue($icon['uncertain']);
        $this->assertSame(30, $icon['probability']);
        $this->assertFalse($icon['tempo']);
        $this->assertSame([['title' => null, 'lines' => ['Gusting Wind', '30% probability']]], $icon['sections']);
    }

    // -------------------------------------------------------------------------
    // GET /api/airports?q=
    // -------------------------------------------------------------------------

    public function test_autocomplete_matches_icao_and_iata_prefixes_but_not_names(): void
    {
        $this->airports['KJFK']->update(['iata_code' => 'JFK']);

        $this->assertNotContains('ENGM', collect($this->api('/api/airports?q=oslo')->json('data'))->pluck('icao'));
        $this->assertSame('KJFK', $this->api('/api/airports?q=JFK')->json('data.0.icao'));

        $response = $this->api('/api/airports?q=ENGM');
        $response->assertStatus(200)->assertJsonPath('data.0', [
            'icao' => 'ENGM',
            'iata' => null,
            'name' => 'Oslo Airport, Gardermoen',
            'country' => 'NO',
            'lat' => 60.19,
            'lon' => 11.1,
            'type' => 'large_airport',
        ]);
    }

    public function test_autocomplete_puts_exact_matches_first_and_limits_to_ten(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->makeAirport(sprintf('XQ%02d', $i), 'Xq Field ' . $i);
        }
        $this->makeAirport('XQ', 'Exact Strip');

        $icaos = collect($this->api('/api/airports?q=XQ')->assertStatus(200)->json('data'))->pluck('icao');

        $this->assertCount(10, $icaos);
        $this->assertSame('XQ', $icaos->first());
    }

    public function test_autocomplete_skips_closed_airports_and_treats_wildcards_literally(): void
    {
        $this->makeAirport('XQCL', 'Closed Field')->update(['type' => 'closed']);

        $this->assertEmpty($this->api('/api/airports?q=XQCL')->json('data'));
        $this->assertEmpty($this->api('/api/airports?q=%25%25')->json('data'));
    }

    public function test_autocomplete_requires_two_characters(): void
    {
        $this->api('/api/airports?q=E')->assertStatus(422)->assertJsonValidationErrors('q');
    }

    // -------------------------------------------------------------------------
    // GET /api/config
    // -------------------------------------------------------------------------

    public function test_config_returns_option_lists_with_cache_header(): void
    {
        $response = $this->api('/api/config');

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => ['continents', 'destinations', 'aircraftTypes', 'scoreTypes', 'defaults']])
            ->assertJsonPath('data.continents.EU', 'Europe')
            ->assertJsonPath('data.aircraftTypes.JM', ['name' => 'Narrow Body', 'description' => 'B737/A320/E190 etc.'])
            ->assertJsonPath('data.scoreTypes.METAR_WINDY.icon', 'fa-windsock')
            ->assertJsonPath('data.destinations.Continents.C-EU', 'Europe')
            ->assertJsonPath('data.defaults.rwyLengthMax', 17000);

        $cacheControl = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=3600', $cacheControl);
    }
}
