<?php

namespace Tests\Feature;

use App\Models\Scenery;
use App\Models\SceneryDeveloper;
use App\Models\Simulator;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SceneryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.fsaddoncompare_key' => 'secret']);
    }

    // -------------------------------------------------------------------------
    // Browse page
    // -------------------------------------------------------------------------

    public function test_scenery_page_maps_every_airport_with_published_scenery(): void
    {
        $this->publishScenery('EDDM', 'MSFS2024');
        $this->publishScenery('EDDF', 'XP12');

        $response = $this->get('/scenery');

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page->component('Scenery')
            ->where('filteredSimulator', null)
            ->where('simulators', fn ($simulators) => collect($simulators)->sort()->values()->all() === ['MSFS2024', 'XP12'])
            ->missing('airportMapData')
            ->loadDeferredProps(fn (Assert $loaded) => $loaded->has('airportMapData.EDDM')->has('airportMapData.EDDF')));
    }

    public function test_scenery_page_filters_by_simulator(): void
    {
        $this->publishScenery('EDDM', 'MSFS2024');
        $this->publishScenery('EDDF', 'XP12');

        $response = $this->get('/scenery/XP12');

        $response->assertInertia(fn (Assert $page) => $page->component('Scenery')
            ->where('filteredSimulator', 'XP12')
            ->loadDeferredProps(fn (Assert $loaded) => $loaded->has('airportMapData.EDDF')->missing('airportMapData.EDDM')));
    }

    public function test_unknown_simulator_shows_every_airport(): void
    {
        $this->publishScenery('EDDM', 'MSFS2024');

        $response = $this->get('/scenery/NOPE');

        $response->assertInertia(fn (Assert $page) => $page->where('filteredSimulator', null)
            ->loadDeferredProps(fn (Assert $loaded) => $loaded->has('airportMapData.EDDM')));
    }

    private function publishScenery(string $icao, string $simulator): void
    {
        $developer = SceneryDeveloper::create([
            'icao' => $icao,
            'developer' => "Dev {$icao}",
            'airport_id' => $this->airports[$icao]->id,
        ]);

        Scenery::create([
            'scenery_developer_id' => $developer->id,
            'simulator_id' => Simulator::where('shortened_name', $simulator)->value('id'),
            'link' => "https://example.com/{$icao}",
            'payware' => true,
            'published' => true,
            'source' => 'where2fly',
        ]);
    }

    // -------------------------------------------------------------------------
    // Create page
    // -------------------------------------------------------------------------

    public function test_scenery_create_page_requires_authentication(): void
    {
        $response = $this->get('/scenery/create');

        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_user_can_view_scenery_create_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/scenery/create')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('SceneryCreate')
            ->where('icao', '')
            ->where('existing', null)
            ->has('simulators.0.name'));
    }

    public function test_scenery_create_page_shows_existing_developers_for_known_icao(): void
    {
        $user = User::factory()->create();

        $this->publishScenery('EDDM', 'MSFS2024');

        $this->actingAs($user)->get('/scenery/create?icao=eddm')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('icao', 'EDDM')
            ->has('existing', 1)
            ->where('existing.0.simulator', 'MSFS2024')
            ->where('existing.0.published', true)
            ->where('existing.0.current', false));
    }

    public function test_the_old_airport_param_moves_to_icao_so_the_shell_does_not_select_it(): void
    {
        $this->actingAs(User::factory()->create())->get('/scenery/create?airport=EDDM')
            ->assertRedirect(route('scenery.create', ['icao' => 'EDDM']));
    }

    // -------------------------------------------------------------------------
    // Review (admin)
    // -------------------------------------------------------------------------

    public function test_the_admin_page_lists_unpublished_contributions_with_who_suggested_them(): void
    {
        $admin = User::factory()->admin()->create();
        $this->publishScenery('EDDF', 'XP12');
        $this->publishScenery('EDDM', 'MSFS2024');
        $pending = Scenery::whereHas('developer', fn ($q) => $q->where('icao', 'EDDM'))->first();
        $pending->update(['published' => false, 'suggested_by_user_id' => $admin->id]);

        $this->actingAs($admin)->get('/admin')->assertInertia(fn (Assert $page) => $page
            ->where('stats.sceneries', 2)
            ->where('contributions', [['id' => $pending->id, 'simulator' => 'MSFS2024', 'icao' => 'EDDM', 'suggestedBy' => $admin->username]]));
    }

    public function test_only_an_admin_reviews_a_scenery_and_the_form_gets_it_marked_among_the_existing(): void
    {
        $this->publishScenery('EDDM', 'MSFS2024');
        $scenery = Scenery::first();

        $this->actingAs(User::factory()->create())->get("/scenery/{$scenery->id}/edit")->assertForbidden();
        $this->flushSession();

        $this->actingAs(User::factory()->admin()->create())->get("/scenery/{$scenery->id}/edit")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('SceneryEdit')
                ->where('scenery.icao', 'EDDM')
                ->where('scenery.developer', 'Dev EDDM')
                ->where('scenery.payware', 1)
                ->where('scenery.published', true)
                ->where('suggestedBy', null)
                ->has('existing', 1)
                ->where('existing.0.current', true));
    }

    public function test_an_admin_updates_and_unpublishes_a_scenery(): void
    {
        $this->publishScenery('EDDM', 'MSFS2024');
        $scenery = Scenery::first();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post("/scenery/{$scenery->id}/edit", [
            'icao' => 'eddm', 'developer' => 'Renamed', 'link' => 'https://example.com/new', 'payware' => '0',
            'published' => false, 'suggested_by_user_id' => null,
        ])->assertRedirect(route('admin'));

        $scenery->refresh();
        $this->assertSame('Renamed', $scenery->developer->developer);
        $this->assertSame('https://example.com/new', $scenery->link);
        $this->assertFalse((bool) $scenery->published);
        $this->assertSame($admin->id, $scenery->suggested_by_user_id);
    }

    public function test_only_an_admin_changes_or_deletes_a_scenery(): void
    {
        $this->publishScenery('EDDM', 'MSFS2024');
        $scenery = Scenery::first();
        $link = $scenery->link;

        $this->get("/scenery/{$scenery->id}/delete")->assertRedirect(route('login'));

        $user = User::factory()->create();
        $this->actingAs($user)->get("/scenery/{$scenery->id}/delete")->assertForbidden();
        $this->actingAs($user)->post("/scenery/{$scenery->id}/edit", [
            'icao' => 'EDDM', 'developer' => 'Mine', 'link' => 'https://example.com/mine', 'payware' => '0', 'published' => true,
        ])->assertForbidden();
        $this->assertSame($link, $scenery->refresh()->link);

        $this->flushSession();
        $this->actingAs(User::factory()->admin()->create())->get("/scenery/{$scenery->id}/delete")
            ->assertRedirect(route('admin'))->assertSessionHas('success');
        $this->assertModelMissing($scenery);
    }

    // -------------------------------------------------------------------------
    // Store suggestion
    // -------------------------------------------------------------------------

    public function test_user_can_submit_a_scenery_suggestion(): void
    {
        $user = User::factory()->create();
        $simulator = Simulator::first();

        $response = $this->actingAs($user)->post('/scenery/create', [
            'icao' => 'EDDM',
            'developer' => 'Aerosoft',
            'link' => 'https://www.aerosoft.com/eddm',
            'payware' => '1',
            'simulators' => [$simulator->id],
        ]);

        $response->assertRedirect(route('scenery.create'));
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('scenery_developers', [
            'icao' => 'EDDM',
            'developer' => 'Aerosoft',
        ]);
    }

    public function test_scenery_suggestion_is_stored_as_unpublished(): void
    {
        $user = User::factory()->create();
        $simulator = Simulator::first();

        $this->actingAs($user)->post('/scenery/create', [
            'icao' => 'EDDM',
            'developer' => 'Orbx',
            'link' => 'https://orbxdirect.com/eddm',
            'payware' => '1',
            'simulators' => [$simulator->id],
        ]);

        $developer = SceneryDeveloper::where('developer', 'Orbx')->where('icao', 'EDDM')->first();
        $this->assertNotNull($developer);

        $scenery = Scenery::where('scenery_developer_id', $developer->id)->first();
        $this->assertNotNull($scenery);
        $this->assertFalse((bool) $scenery->published);
    }

    public function test_scenery_suggestion_fails_with_invalid_icao(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/scenery/create', [
            'icao' => 'ZZZZ', // does not exist in airports table
            'developer' => 'SomeDev',
            'link' => 'https://example.com',
            'payware' => '0',
            'simulators' => [1],
        ]);

        $response->assertSessionHasErrors('icao');
    }

    public function test_scenery_suggestion_fails_with_invalid_url(): void
    {
        $user = User::factory()->create();
        $simulator = Simulator::first();

        $response = $this->actingAs($user)->post('/scenery/create', [
            'icao' => 'EDDM',
            'developer' => 'BadLinkDev',
            'link' => 'not-a-url',
            'payware' => '0',
            'simulators' => [$simulator->id],
        ]);

        $response->assertSessionHasErrors('link');
    }

    public function test_scenery_suggestion_requires_at_least_one_simulator(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/scenery/create', [
            'icao' => 'EDDM',
            'developer' => 'NoSimDev',
            'link' => 'https://example.com',
            'payware' => '0',
            // simulators intentionally omitted
        ]);

        $response->assertSessionHasErrors('simulators');
    }

    public function test_scenery_suggestion_associates_suggested_by_user(): void
    {
        $user = User::factory()->create();
        $simulator = Simulator::first();

        $this->actingAs($user)->post('/scenery/create', [
            'icao' => 'EDDM',
            'developer' => 'UserSceneryDev',
            'link' => 'https://userscenery.com',
            'payware' => '0',
            'simulators' => [$simulator->id],
        ]);

        $developer = SceneryDeveloper::where('developer', 'UserSceneryDev')->first();
        $scenery = Scenery::where('scenery_developer_id', $developer->id)->first();

        $this->assertEquals($user->id, $scenery->suggested_by_user_id);
    }

    public function test_duplicate_developer_is_reused_for_new_simulator(): void
    {
        $user = User::factory()->create();
        $simulators = Simulator::take(2)->get();

        // First suggestion
        $this->actingAs($user)->post('/scenery/create', [
            'icao' => 'EDDM',
            'developer' => 'SharedDev',
            'link' => 'https://shared.com',
            'payware' => '0',
            'simulators' => [$simulators[0]->id],
        ]);

        // Second suggestion with same developer – should not create a new SceneryDeveloper row
        $this->actingAs($user)->post('/scenery/create', [
            'icao' => 'EDDM',
            'developer' => 'SharedDev',
            'link' => 'https://shared.com/v2',
            'payware' => '0',
            'simulators' => [$simulators[1]->id],
        ]);

        $count = SceneryDeveloper::where('developer', 'SharedDev')->where('icao', 'EDDM')->count();
        $this->assertEquals(1, $count);
    }

    // -------------------------------------------------------------------------
    // Map scenery endpoint / FSAddonCompare fallback
    // -------------------------------------------------------------------------

    private function cacheScenery(string $developer, int $simulatorId, ?int $sourceReferenceId, string $link): Scenery
    {
        $developerModel = SceneryDeveloper::firstOrCreate([
            'icao' => 'EDDM',
            'developer' => $developer,
        ], [
            'airport_id' => $this->airports['EDDM']->id,
        ]);

        return Scenery::create([
            'scenery_developer_id' => $developerModel->id,
            'simulator_id' => $simulatorId,
            'link' => $link,
            'payware' => true,
            'published' => true,
            'source' => $sourceReferenceId ? 'fsaddoncompare' : 'where2fly',
            'source_reference_id' => $sourceReferenceId,
        ]);
    }

    private function fsacProduct(int $id, string $developer): array
    {
        return [
            'id' => $id,
            'developer' => $developer,
            'name' => $developer . ' EDDM',
            'link' => 'https://www.fsaddoncompare.com/product/' . $id . '/EDDM',
            'ratingAverage' => 4.5,
            'simulatorVersions' => ['MSFS2020'],
            'prices' => [[
                'store' => 'Contrail',
                'link' => 'https://r.fsaddoncompare.com?url=https%3A%2F%2Fcontrail.shop%2Fproducts%2Feddm-' . $id,
                'simulatorVersions' => ['MSFS2020'],
                'currencyPrice' => ['AUD' => 34.84, 'CAD' => 34.39, 'EUR' => 20.97, 'GBP' => 18.31, 'USD' => 24.98],
                'isDeveloper' => false,
            ]],
        ];
    }

    private function fakeFsac(array $results): void
    {
        Http::fake(['api.fsaddoncompare.com/*' => Http::response([
            'metadata' => ['total' => count($results), 'page' => 1, 'results' => count($results)],
            'results' => $results ?: null,
        ], 200)]);
    }

    private function getScenery()
    {
        return $this->postJson(route('api.airport.scenery'), ['airportIcao' => 'EDDM']);
    }

    public function test_cached_scenery_is_returned_when_fsac_knows_nothing_about_the_airport(): void
    {
        // A delisted ICAO still answers 200, with a null results payload
        $this->cacheScenery('Burning Blue Design', 1, 2758, 'https://orbxdirect.com/product/eddm-msfs');
        $this->fakeFsac([]);

        $response = $this->getScenery();

        $response->assertStatus(200);
        $response->assertJsonPath('data.MSFS2020.0.developer', 'Burning Blue Design');
        $response->assertJsonPath('data.MSFS2020.0.fsac', false);
    }

    public function test_cached_scenery_is_returned_when_fsac_errors(): void
    {
        $this->cacheScenery('Burning Blue Design', 1, 2758, 'https://orbxdirect.com/product/eddm-msfs');
        Http::fake(['api.fsaddoncompare.com/*' => Http::response('Not Found', 404)]);

        $response = $this->getScenery();

        $response->assertStatus(200);
        $response->assertJsonPath('data.MSFS2020.0.developer', 'Burning Blue Design');
    }

    public function test_cached_scenery_is_returned_when_fsac_is_unreachable(): void
    {
        $this->cacheScenery('Burning Blue Design', 1, 2758, 'https://orbxdirect.com/product/eddm-msfs');
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host'));

        $response = $this->getScenery();

        $response->assertStatus(200);
        $response->assertJsonPath('data.MSFS2020.0.developer', 'Burning Blue Design');
    }

    public function test_delisted_product_falls_back_to_cache_while_listed_products_come_from_fsac(): void
    {
        $this->cacheScenery('sim-wings', 1, 4270, 'https://contrail.shop/products/eddm-4270');
        $this->cacheScenery('Burning Blue Design', 1, 2758, 'https://orbxdirect.com/product/eddm-msfs');
        $this->fakeFsac([$this->fsacProduct(4270, 'sim-wings')]);

        $response = $this->getScenery();

        $response->assertStatus(200);
        $sceneries = collect($response->json('data.MSFS2020'));
        $this->assertEquals(2, $sceneries->count());
        $this->assertTrue($sceneries->firstWhere('developer', 'sim-wings')['fsac']);
        $this->assertFalse($sceneries->firstWhere('developer', 'Burning Blue Design')['fsac']);
    }

    public function test_product_returned_by_fsac_is_not_duplicated_by_its_cached_copy(): void
    {
        $this->cacheScenery('sim-wings', 1, 4270, 'https://contrail.shop/products/eddm-4270');
        $this->fakeFsac([$this->fsacProduct(4270, 'sim-wings')]);

        $response = $this->getScenery();

        $response->assertStatus(200);
        $this->assertEquals(1, count($response->json('data.MSFS2020')));
        $response->assertJsonPath('data.MSFS2020.0.fsac', true);
    }

    public function test_sale_and_old_price_come_from_the_cheapest_store(): void
    {
        $product = $this->fsacProduct(4270, 'sim-wings');
        $regular = $product['prices'][0];
        $oldPrice = ['AUD' => 49.84, 'CAD' => 48.39, 'EUR' => 29.97, 'GBP' => 26.31, 'USD' => 35.98];
        $product['prices'] = [
            array_replace_recursive($regular, ['currencyPrice' => ['EUR' => 25.50], 'onSale' => false, 'currencyOldPrice' => null]),
            [...$regular, 'onSale' => true, 'currencyOldPrice' => $oldPrice],
        ];
        $this->fakeFsac([$product]);

        $this->getScenery()
            ->assertStatus(200)
            ->assertJsonPath('data.MSFS2020.0.cheapestPrice.EUR', 20.97)
            ->assertJsonPath('data.MSFS2020.0.onSale', true)
            ->assertJsonPath('data.MSFS2020.0.oldPrice', $oldPrice);
    }

    public function test_a_store_without_sale_fields_is_returned_as_not_on_sale(): void
    {
        $this->fakeFsac([$this->fsacProduct(4270, 'sim-wings')]);

        $this->getScenery()
            ->assertStatus(200)
            ->assertJsonPath('data.MSFS2020.0.onSale', null)
            ->assertJsonPath('data.MSFS2020.0.oldPrice', null);
    }

    public function test_flightsim_row_sharing_an_fsac_reference_id_is_still_returned(): void
    {
        $this->cacheScenery('sim-wings', 1, 4270, 'https://contrail.shop/products/eddm-4270');
        $this->cacheScenery('freeware-dev', 1, null, 'https://flightsim.to/addon/4270/eddm-freeware')
            ->update(['source' => 'flightsim.to', 'source_reference_id' => 4270]);
        $this->fakeFsac([$this->fsacProduct(4270, 'sim-wings')]);

        $sceneries = collect($this->getScenery()->json('data.MSFS2020'));

        $this->assertEquals(2, $sceneries->count());
        $this->assertFalse($sceneries->firstWhere('developer', 'freeware-dev')['fsac']);
    }

    public function test_local_row_for_a_store_link_fsac_returned_is_not_duplicated(): void
    {
        $this->cacheScenery('freeware-dev', 1, null, 'https://flightsim.to/addon/555/eddm-freeware')
            ->update(['source' => 'flightsim.to', 'source_reference_id' => 555]);
        $product = $this->fsacProduct(9001, 'freeware-dev');
        $product['prices'][0]['link'] = 'https://r.fsaddoncompare.com?url=https%3A%2F%2Fwww.flightsim.to%2Ffile%2F555%2Feddm';
        $product['prices'][0]['currencyPrice']['EUR'] = 0;
        $this->fakeFsac([$product]);

        $sceneries = $this->getScenery()->json('data.MSFS2020');

        $this->assertEquals(1, count($sceneries));
        $this->assertTrue($sceneries[0]['fsac']);
    }

    public function test_local_payware_copy_is_hidden_when_fsac_lists_the_same_developer(): void
    {
        $this->cacheScenery('sim-wings', 1, null, 'https://flightsim.to/addon/777/eddm-pro')
            ->update(['source' => 'flightsim.to', 'source_reference_id' => 777]);
        $this->cacheScenery('sim-wings', 1, null, 'https://flightsim.to/addon/778/eddm-lite')
            ->update(['source' => 'flightsim.to', 'source_reference_id' => 778, 'payware' => false]);
        $this->fakeFsac([$this->fsacProduct(4270, 'Sim-Wings')]);

        $sceneries = collect($this->getScenery()->json('data.MSFS2020'));

        $this->assertEquals(2, $sceneries->count());
        $this->assertTrue($sceneries->contains(fn ($s) => $s['fsac']));
        $this->assertTrue($sceneries->contains(fn ($s) => ! $s['fsac'] && str_contains($s['link'], '/778/')));
    }

    public function test_a_delisted_paid_scenery_stays_when_its_developer_has_another_one_listed(): void
    {
        $this->cacheScenery('sim-wings', 1, 4270, 'https://contrail.shop/products/eddm-4270');
        $this->cacheScenery('sim-wings', 1, 4271, 'https://contrail.shop/products/eddm-4271');
        $this->fakeFsac([$this->fsacProduct(4270, 'sim-wings')]);

        $sceneries = collect($this->getScenery()->json('data.MSFS2020'));

        $this->assertEquals(2, $sceneries->count());
        $this->assertTrue($sceneries->contains(fn ($s) => ! $s['fsac'] && str_contains($s['link'], 'eddm-4271')));
    }

    public function test_scenery_endpoint_returns_404_when_nothing_is_cached_and_fsac_is_empty(): void
    {
        $this->fakeFsac([]);

        $this->getScenery()->assertStatus(404);
    }

    public function test_unpublished_cached_scenery_is_not_returned_on_fsac_miss(): void
    {
        $scenery = $this->cacheScenery('Burning Blue Design', 1, 2758, 'https://orbxdirect.com/product/eddm-msfs');
        $scenery->update(['published' => false]);
        $this->fakeFsac([]);

        $this->getScenery()->assertStatus(404);
    }
}
