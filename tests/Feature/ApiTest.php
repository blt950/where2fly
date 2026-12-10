<?php

namespace Tests\Feature;

use App\Http\Controllers\TopController;
use App\Models\Airport;
use App\Models\ApiKey;
use App\Models\ApiLog;
use App\Models\Simulator;
use App\Models\User;
use App\Models\UserList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase;

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Create an API key that accepts requests from any IP.
     */
    private function createApiKey(string $prefix = 'test-api-key-', string $ip = '*'): ApiKey
    {
        return ApiKey::create([
            'key' => $prefix . uniqid(),
            'name' => 'Test Key',
            'ip_address' => $ip,
            'disabled' => false,
        ]);
    }

    // -------------------------------------------------------------------------
    // Authentication check endpoint (no token required)
    // -------------------------------------------------------------------------

    public function test_authenticated_check_returns_false_for_guest(): void
    {
        $response = $this->getJson('/api/user/authenticated');

        $response->assertStatus(200)
            ->assertJson(['data' => false]);
    }

    public function test_authenticated_check_returns_true_for_logged_in_user(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/user/authenticated');

        $response->assertStatus(200)
            ->assertJson(['data' => true]);
    }

    // -------------------------------------------------------------------------
    // Airport map data endpoint (no token required)
    // -------------------------------------------------------------------------

    public function test_get_mapdata_from_known_icao_returns_success(): void
    {
        $response = $this->postJson('/api/mapdata/icao', ['icao' => 'KLAX']);

        $response->assertStatus(200)
            ->assertJsonPath('message', 'Success');
    }

    public function test_get_mapdata_from_unknown_icao_returns_validation_error(): void
    {
        $response = $this->postJson('/api/mapdata/icao', ['icao' => 'ZZZZ']);

        // 'exists:airports,icao' validation fails → 422
        $response->assertStatus(422);
    }

    public function test_get_mapdata_requires_icao_field(): void
    {
        $response = $this->postJson('/api/mapdata/icao', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('icao');
    }

    // -------------------------------------------------------------------------
    // Protected API search (requires bearer token)
    // -------------------------------------------------------------------------

    public function test_api_search_requires_valid_token(): void
    {
        $response = $this->postJson('/api/search', [
            'codeletter' => 'JS',
            'departure' => 'KLAX',
        ]);

        $response->assertStatus(401);
    }

    public function test_api_search_is_rejected_with_disabled_token(): void
    {
        $key = $this->createApiKey();
        $key->disabled = true;
        $key->save();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JS',
            'departure' => 'KLAX',
        ]);

        $response->assertStatus(403);
    }

    public function test_api_search_fails_validation_without_codeletter(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'departure' => 'KLAX',
        ]);

        // Missing required 'codeletter' → 422 unprocessable
        $response->assertStatus(422);
    }

    public function test_api_search_rejects_unknown_score_reason(): void
    {
        $key = $this->createApiKey();

        // An unknown reason makes every EXISTS chain unsatisfiable — it must
        // fail validation instead of running a guaranteed-empty search
        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JS',
            'departure' => 'KLAX',
            'scores' => ['METAR_VATSIM_ATC' => 1],
        ]);

        $response->assertStatus(422);
    }

    public function test_api_search_rejects_non_array_scores(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JS',
            'departure' => 'KLAX',
            'scores' => 'foo',
        ]);

        $response->assertStatus(422);
    }

    public function test_api_search_rejects_out_of_range_score_value(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JS',
            'departure' => 'KLAX',
            'scores' => ['VATSIM_ATC' => 5],
        ]);

        $response->assertStatus(422);
    }

    public function test_api_search_accepts_valid_scores(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JS',
            'departure' => 'KLAX',
            'scores' => ['VATSIM_ATC' => 1, 'METAR_FOGGY' => -1],
        ]);

        $response->assertStatus(200);
    }

    public function test_api_search_restricts_results_to_distance_bounds(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JM',
            'departure' => 'ENGM',
            'distanceMin' => 300,
            'distanceMax' => 500,
        ]);

        $response->assertStatus(200);

        $arrivals = collect($response->json('data.arrivals'));
        $this->assertTrue($arrivals->isNotEmpty());
        $this->assertTrue($arrivals->every(fn ($a) => $a['distanceNm'] >= 300 && $a['distanceNm'] <= 500));
    }

    public function test_api_search_rejects_negative_distance(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JM',
            'departure' => 'ENGM',
            'distanceMin' => -100,
        ]);

        $response->assertStatus(422);
    }

    public function test_api_search_returns_error_when_both_arrival_and_departure_given(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JS',
            'departure' => 'KLAX',
            'arrival' => 'KSFO',
        ]);

        $response->assertStatus(400);
    }

    public function test_api_search_without_icao_picks_a_random_departure(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JM',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('meta.randomAnchor', true)
            ->assertJsonPath('meta.anchorRole', 'departure');
        $this->assertSame($response->json('meta.anchor'), $response->json('data.departure.icao'));
        $this->assertNotEmpty($response->json('data.arrivals'));
    }

    public function test_api_search_with_blank_arrival_picks_a_random_arrival(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JM',
            'arrival' => '',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('meta.randomAnchor', true)
            ->assertJsonPath('meta.anchorRole', 'arrival');
        $this->assertSame($response->json('meta.anchor'), $response->json('data.arrivals.icao'));
        $this->assertNotEmpty($response->json('data.departure'));
    }

    public function test_api_search_random_anchor_is_drawn_within_range_of_the_filters(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JM',
            'airtimeMax' => 2,
            'destinations' => ['countries' => ['NO']],
            'scores' => ['METAR_WINDY' => 1],
        ]);

        $response->assertStatus(200);
        $this->assertSame(['ENBR'], collect($response->json('data.arrivals'))->pluck('icao')->all());
    }

    public function test_api_search_random_anchor_returns_404_when_nothing_matches(): void
    {
        $key = $this->createApiKey();

        $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JM',
            'arrivalWhitelist' => ['ZZZZ'],
        ])->assertStatus(404);
    }

    // -------------------------------------------------------------------------
    // Authenticated list airports endpoint
    // -------------------------------------------------------------------------

    public function test_list_airports_endpoint_requires_auth(): void
    {
        $response = $this->getJson('/api/lists/airports');

        $response->assertStatus(401);
    }

    public function test_list_airports_endpoint_returns_success_for_authenticated_user(): void
    {
        $user = User::factory()->create();
        $simulator = Simulator::first();
        UserList::create([
            'name' => 'API Test List',
            'color' => '#FF0000',
            'simulator_id' => $simulator->id,
            'user_id' => $user->id,
            'public' => false,
            'hidden' => false,
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/lists/airports');

        $response->assertStatus(200)
            ->assertJsonPath('message', 'Success');
    }

    public function test_list_airports_endpoint_groups_airports_per_list(): void
    {
        $user = User::factory()->create();
        $simulator = Simulator::first();
        $airport = Airport::first();

        $list = UserList::create([
            'name' => 'Grouped List',
            'color' => '#00FF00',
            'simulator_id' => $simulator->id,
            'user_id' => $user->id,
            'public' => false,
            'hidden' => false,
        ]);
        $list->airports()->attach($airport->id);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/lists/airports');

        // The map toggles each list on its own, so identity has to survive the response.
        $response->assertStatus(200)
            ->assertJsonPath('data.0.id', $list->id)
            ->assertJsonPath('data.0.name', 'Grouped List')
            ->assertJsonPath('data.0.color', '#00FF00')
            ->assertJsonPath('data.0.airports.' . $airport->icao . '.icao', $airport->icao)
            ->assertJsonPath('data.0.airports.' . $airport->icao . '.color', '#00FF00');
    }

    public function test_list_airports_endpoint_returns_hidden_lists_with_their_flag(): void
    {
        $user = User::factory()->create();
        $simulator = Simulator::first();

        UserList::create([
            'name' => 'Hidden List',
            'color' => '#0000FF',
            'simulator_id' => $simulator->id,
            'user_id' => $user->id,
            'public' => false,
            'hidden' => true,
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/lists/airports');

        // Hidden lists still ship, so the map can offer them as an unchecked toggle.
        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Hidden List')
            ->assertJsonPath('data.0.hidden', true);
    }

    public function test_list_visibility_endpoint_persists_hidden_state(): void
    {
        $user = User::factory()->create();
        $list = $this->makeList($user, 'Toggleable List');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/lists/' . $list->id . '/visibility', ['hidden' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.hidden', true);

        $this->assertTrue($list->fresh()->hidden);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/lists/' . $list->id . '/visibility', ['hidden' => false])
            ->assertStatus(200);

        $this->assertFalse($list->fresh()->hidden);
    }

    public function test_list_visibility_endpoint_requires_a_boolean(): void
    {
        $user = User::factory()->create();
        $list = $this->makeList($user, 'Validated List');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/lists/' . $list->id . '/visibility', ['hidden' => 'maybe'])
            ->assertStatus(422);
    }

    public function test_list_visibility_endpoint_rejects_another_users_list(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $list = $this->makeList($owner, 'Private List');

        $this->actingAs($stranger, 'sanctum')
            ->postJson('/api/lists/' . $list->id . '/visibility', ['hidden' => true])
            ->assertStatus(403);

        $this->assertFalse($list->fresh()->hidden);
    }

    public function test_list_visibility_endpoint_rejects_guests(): void
    {
        $list = $this->makeList(User::factory()->create(), 'Guarded List');

        $this->postJson('/api/lists/' . $list->id . '/visibility', ['hidden' => true])
            ->assertStatus(401);
    }

    private function makeList(User $user, string $name): UserList
    {
        return UserList::create([
            'name' => $name,
            'color' => '#00FF00',
            'simulator_id' => Simulator::first()->id,
            'user_id' => $user->id,
            'public' => false,
            'hidden' => false,
        ]);
    }

    // -------------------------------------------------------------------------
    // Fetching data fails gracefully
    // -------------------------------------------------------------------------

    public function test_airport_endpoint_returns_422_for_nonexistent_airport_id(): void
    {
        $response = $this->postJson('/api/airport', [
            'secondaryAirport' => 999999,
        ]);

        // 'exists:airports,id' fails → 422
        $response->assertStatus(422);
    }

    public function test_airport_endpoint_returns_422_when_required_field_is_missing(): void
    {
        $response = $this->postJson('/api/airport', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('secondaryAirport');
    }

    // -------------------------------------------------------------------------
    // Resource fields for the app (coordinates, type, score icons)
    // -------------------------------------------------------------------------

    private const APP_FIELDS = ['lat', 'lon', 'type', 'elevationFt', 'scoreIcons'];

    private const LEGACY_FIELDS = ['name', 'icao', 'iata', 'continent', 'country', 'region', 'metar', 'taf', 'longestRwyFt', 'scores'];

    public function test_api_search_from_departure_returns_meta_and_app_fields(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JM',
            'departure' => 'ENGM',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('meta.anchor', 'ENGM')
            ->assertJsonPath('meta.anchorRole', 'departure')
            ->assertJsonPath('meta.suggestionRole', 'arrival')
            ->assertJsonPath('meta.noInterestingScores', false)
            ->assertJsonStructure(['meta' => ['generatedAt']])
            ->assertJsonStructure(['data' => [
                'departure' => [...self::LEGACY_FIELDS, ...self::APP_FIELDS],
                'arrivals' => ['*' => [...self::LEGACY_FIELDS, ...self::APP_FIELDS, 'airtime', 'distanceNm', 'isAirforcebase', 'hasAirlineService', 'forecastSource', 'rank', 'scoreCount']],
            ]]);

        $anchor = $response->json('data.departure');
        $this->assertEqualsWithDelta(60.19, $anchor['lat'], 0.001);
        $this->assertEqualsWithDelta(11.10, $anchor['lon'], 0.001);
        $this->assertSame('large_airport', $anchor['type']);
        $this->assertSame(681, $anchor['elevationFt']);
        $this->assertArrayNotHasKey('rank', $anchor);

        $arrivals = collect($response->json('data.arrivals'));
        $this->assertTrue($arrivals->isNotEmpty());
        $this->assertSame(range(1, $arrivals->count()), $arrivals->pluck('rank')->all());
    }

    public function test_api_search_from_arrival_keeps_legacy_data_layout(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JM',
            'arrival' => 'ENGM',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('meta.anchorRole', 'arrival')
            ->assertJsonPath('meta.suggestionRole', 'departure')
            // Existing integrators: the anchor still sits in `arrivals`, the suggestions in `departure`
            ->assertJsonPath('data.arrivals.icao', 'ENGM');

        $suggestions = collect($response->json('data.departure'));
        $this->assertTrue($suggestions->isNotEmpty());
        $this->assertTrue($suggestions->every(fn ($s) => $s['forecastSource'] === 'metar'));
    }

    public function test_api_search_score_icons_carry_highlight_and_label(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/search', [
            'codeletter' => 'JM',
            'departure' => 'ENGM',
            'scores' => ['METAR_WINDY' => 1],
        ]);

        $response->assertStatus(200);
        $bergen = collect($response->json('data.arrivals'))->firstWhere('icao', 'ENBR');
        $this->assertNotNull($bergen);

        $icon = collect($bergen['scoreIcons'])->firstWhere('reason', 'METAR_WINDY');
        $this->assertSame([
            'reason' => 'METAR_WINDY',
            'icon' => 'fa-windsock',
            'label' => 'Windy',
            'uncertain' => false,
            'probability' => null,
            'tempo' => false,
            'facilities' => [],
            'sections' => [['title' => null, 'lines' => ['Windy']]],
            'highlighted' => true,
        ], $icon);
    }

    // -------------------------------------------------------------------------
    // Top
    // -------------------------------------------------------------------------

    private function getTop(string $uri): TestResponse
    {
        return $this->withToken($this->createApiKey()->key)->getJson($uri);
    }

    public static function continentProvider(): array
    {
        return array_map(fn ($code) => [$code], array_combine(array_keys(TopController::CONTINENTS), array_keys(TopController::CONTINENTS)));
    }

    #[DataProvider('continentProvider')]
    public function test_api_top_accepts_every_continent(string $continent): void
    {
        $response = $this->getTop('/api/top?aircraft=all&limit=30&continent=' . $continent);

        $response->assertStatus(200);
        foreach ($response->json('data') as $airport) {
            $this->assertSame($continent, $airport['continent']);
        }
    }

    public function test_api_top_requires_a_token(): void
    {
        $this->getJson('/api/top')->assertStatus(401);
        $this->assertSame(0, ApiLog::count());
    }

    public function test_api_top_is_logged(): void
    {
        $key = $this->createApiKey();

        $this->withToken($key->key)->getJson('/api/top')->assertStatus(200);

        $this->assertSame(['api/top'], ApiLog::where('api_key_id', $key->id)->pluck('endpoint')->all());
    }

    public function test_api_top_rejects_unknown_continent(): void
    {
        $this->getTop('/api/top?continent=XX')->assertStatus(422)->assertJsonValidationErrors('continent');
    }

    public function test_api_top_returns_ranked_app_fields(): void
    {
        $response = $this->getTop('/api/top?aircraft=all&limit=30');

        $response->assertStatus(200)
            ->assertJsonStructure(['data' => ['*' => [...self::LEGACY_FIELDS, ...self::APP_FIELDS, 'rank']]]);

        $ranks = collect($response->json('data'))->pluck('rank')->all();
        $this->assertNotEmpty($ranks);
        $this->assertSame(range(1, count($ranks)), $ranks);
    }

    public function test_api_top_defaults_to_jm_and_all_disables_the_aircraft_filter(): void
    {
        Airport::where('icao', 'EDDB')->first()->runways()->update(['length_ft' => 3000]);

        $default = collect($this->getTop('/api/top?limit=30')->assertStatus(200)->json('data'))->pluck('icao');
        $all = collect($this->getTop('/api/top?limit=30&aircraft=all')->assertStatus(200)->json('data'))->pluck('icao');
        $light = collect($this->getTop('/api/top?limit=30&aircraft=GA')->assertStatus(200)->json('data'))->pluck('icao');

        $this->assertFalse($default->contains('EDDB'));
        $this->assertTrue($all->contains('EDDB'));
        $this->assertTrue($light->contains('EDDB'));
        $this->getTop('/api/top?aircraft=B737')->assertStatus(422);
    }

    public function test_api_top_exclude_vatsim_drops_vatsim_only_airports(): void
    {
        $included = collect($this->getTop('/api/top?limit=30&aircraft=all')->json('data'))->pluck('icao');
        $excluded = collect($this->getTop('/api/top?limit=30&aircraft=all&exclude=vatsim')->json('data'))->pluck('icao');

        $this->assertTrue($included->contains('LFPG'));
        $this->assertFalse($excluded->contains('LFPG'));
        $this->assertTrue($excluded->contains('ENBR'));
        $this->getTop('/api/top?exclude=METAR_WINDY')->assertStatus(422);
    }

    public function test_api_top_whitelist_accepts_the_same_options(): void
    {
        $key = $this->createApiKey();

        $response = $this->withToken($key->key)->postJson('/api/top', [
            'whitelist' => ['LFPG', 'ENBR'],
            'aircraft' => 'all',
            'exclude' => 'vatsim',
        ]);

        $response->assertStatus(200);
        $this->assertSame(['ENBR'], collect($response->json('data'))->pluck('icao')->all());
        $response->assertJsonPath('data.0.rank', 1);
    }

    // -------------------------------------------------------------------------
    // Access for the app: wildcard keys, kill switch, per-key limits, client header
    // -------------------------------------------------------------------------

    public function test_wildcard_key_works_from_any_ip_and_bound_key_does_not(): void
    {
        $wildcard = $this->createApiKey();
        $bound = $this->createApiKey('bound-', '198.51.100.1');

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withToken($wildcard->key)->getJson('/api/top')->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->withToken($bound->key)->getJson('/api/top')->assertStatus(401);
    }

    public function test_disabled_key_gets_403_on_new_endpoints(): void
    {
        $key = $this->createApiKey('efbx-');
        $key->disabled = true;
        $key->save();

        $this->withToken($key->key)->getJson('/api/airports/ENGM')->assertStatus(403);
    }

    #[DataProvider('appEndpointProvider')]
    public function test_app_endpoints_reject_other_keys(string $uri): void
    {
        $key = $this->createApiKey();

        $this->withToken($key->key)->getJson($uri)->assertStatus(403);
        $this->assertSame(0, ApiLog::count());
    }

    public static function appEndpointProvider(): array
    {
        return [['/api/config'], ['/api/airports?q=EN'], ['/api/airports/ENGM']];
    }

    public function test_per_key_limit_returns_429(): void
    {
        config(['services.api_limits.per_key' => 2]);
        $key = $this->createApiKey();

        $this->withToken($key->key)->getJson('/api/top')->assertStatus(200);
        $this->withToken($key->key)->getJson('/api/top')->assertStatus(200);
        $this->withToken($key->key)->getJson('/api/top')->assertStatus(429);
    }

    public function test_search_has_its_own_stricter_per_key_limit(): void
    {
        config(['services.api_limits.search_per_key' => 1]);
        $key = $this->createApiKey();
        $payload = ['codeletter' => 'JM', 'departure' => 'ENGM'];

        $this->withToken($key->key)->postJson('/api/search', $payload)->assertStatus(200);
        $this->withToken($key->key)->postJson('/api/search', $payload)->assertStatus(429);
        $this->withToken($key->key)->getJson('/api/top')->assertStatus(200);
    }

    public function test_efbx_key_is_exempt_from_the_per_key_limit(): void
    {
        config(['services.api_limits.per_key' => 2]);
        $key = $this->createApiKey('efbx-');

        for ($i = 0; $i < 4; $i++) {
            $this->withToken($key->key)->getJson('/api/config')->assertStatus(200);
        }
    }

    public function test_client_header_is_logged(): void
    {
        $key = $this->createApiKey('efbx-');

        $this->withToken($key->key)->getJson('/api/config', ['X-W2F-Client' => 'efbx/1.0.0'])->assertStatus(200);
        $this->withToken($key->key)->getJson('/api/config')->assertStatus(200);

        $this->assertSame(['efbx/1.0.0', null], ApiLog::where('api_key_id', $key->id)->orderBy('id')->pluck('client')->all());
    }

    public function test_metadata_header_is_logged_and_may_be_blank(): void
    {
        $key = $this->createApiKey('efbx-');
        $installId = '3f6c2a1e-9b7d-4c2e-8f1a-5d4b3c2a1f0e';

        $this->withToken($key->key)->getJson('/api/config', ['X-W2F-Metadata' => $installId])->assertStatus(200);
        $this->withToken($key->key)->getJson('/api/config', ['X-W2F-Metadata' => ''])->assertStatus(200);
        $this->withToken($key->key)->getJson('/api/config')->assertStatus(200);
        $this->withToken($key->key)->getJson('/api/config', ['X-W2F-Metadata' => str_repeat('x', 300)])->assertStatus(200);

        $this->assertSame(
            [$installId, null, null, str_repeat('x', 255)],
            ApiLog::where('api_key_id', $key->id)->orderBy('id')->pluck('metadata')->all()
        );
    }

    public function test_api_logs_are_pruned_after_retention(): void
    {
        $key = $this->createApiKey();
        ApiLog::create(['api_key_id' => $key->id, 'endpoint' => 'api/old', 'time' => now()->subDays(ApiLog::RETENTION_DAYS + 1)]);
        ApiLog::create(['api_key_id' => $key->id, 'endpoint' => 'api/new', 'time' => now()->subDay()]);

        $this->artisan('model:prune', ['--model' => [ApiLog::class]])->assertSuccessful();

        $this->assertSame(['api/new'], ApiLog::where('api_key_id', $key->id)->pluck('endpoint')->all());
    }
}
