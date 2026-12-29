<?php

namespace Tests\Feature;

use App\Models\Scenery;
use App\Models\SceneryDeveloper;
use App\Models\Simulator;
use App\Models\User;
use App\Sceneries\AddonState;
use App\Sceneries\Providers\Flightsim;
use App\Sceneries\Providers\FsAddonCompare;
use App\Sceneries\SceneryItem;
use App\Sceneries\SceneryPage;
use App\Sceneries\SceneryProviders;
use App\Sceneries\SceneryStore;
use App\Sceneries\SyncsCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What every provider shares, tested with one that is unlike the real ones: it sells X-Plane sceneries.
 */
class SceneryProvidersTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<SceneryItem> what the made-up shop has */
    private array $stock = [];

    private bool $shopEnabled = true;

    protected function setUp(): void
    {
        parent::setUp();

        $test = $this;
        $this->app->instance('shop', new class(fn () => $test->stock, fn () => $test->shopEnabled) implements SyncsCatalogue
        {
            public function __construct(private $stock, private $enabled) {}

            public function source(): string
            {
                return 'shop.test';
            }

            public function enabled(): bool
            {
                return ($this->enabled)();
            }

            public function simulators(): array
            {
                return ['XP12', 'MSFS2020'];
            }

            public function linkPattern(): string
            {
                return 'shop[.]test/item/([0-9]+)';
            }

            public function lookupInterval(): int
            {
                return 3600;
            }

            public function claimLookup(string $icao): bool
            {
                return true;
            }

            public function sendLookup(PendingRequest $request, string $icao, int $page = 1): mixed
            {
                return $request->get('https://shop.test/api/' . $icao);
            }

            public function readLookup(mixed $response): ?SceneryPage
            {
                return $response instanceof Response && $response->successful() ? new SceneryPage(($this->stock)()) : null;
            }

            public function updatedSince(int $days): iterable
            {
                yield new SceneryPage(($this->stock)());
            }

            public function state(string $reference): AddonState
            {
                return AddonState::Gone;
            }
        });
        config(['sceneries.providers' => [FsAddonCompare::class, Flightsim::class, 'shop']]);
        Http::fake(['shop.test/*' => Http::response([])]);
    }

    private function item(string $reference, array $overrides = []): SceneryItem
    {
        return new SceneryItem(...array_merge([
            'reference' => $reference,
            'developer' => 'Studio ' . $reference,
            'link' => 'https://shop.test/item/' . $reference,
            'payware' => true,
            'simulators' => ['XP12'],
            'icao' => 'EDDM',
        ], $overrides));
    }

    private function row(array $attributes, string $simulator = 'XP12'): Scenery
    {
        $developer = SceneryDeveloper::firstOrCreate(['icao' => 'EDDM', 'developer' => 'Stored'], ['airport_id' => $this->airports['EDDM']->id]);

        return Scenery::create(array_merge([
            'scenery_developer_id' => $developer->id,
            'simulator_id' => Simulator::where('shortened_name', $simulator)->value('id'),
            'payware' => false,
            'published' => true,
            'source' => 'manual',
        ], $attributes));
    }

    private function openAirport()
    {
        return $this->postJson(route('api.airport.scenery'), ['airportIcao' => 'EDDM']);
    }

    public function test_a_provider_is_added_through_the_config_alone(): void
    {
        $this->stock = [$this->item('7')];

        $this->openAirport()->assertOk()
            ->assertJsonPath('data.XP12.0.developer', 'Studio 7')
            ->assertJsonPath('data.XP12.0.payware', 1)
            ->assertJsonPath('data.XP12.0.linkDomain', 'shop.test');
        $this->assertDatabaseHas('sceneries', ['source' => 'shop.test', 'source_reference_id' => 7]);

        $this->stock[] = $this->item('8');
        $this->artisan('fetch:scenery-updates')->assertSuccessful();
        $this->assertDatabaseHas('sceneries', ['source' => 'shop.test', 'source_reference_id' => 8]);
    }

    public function test_a_disabled_provider_is_not_asked_but_its_sceneries_stay(): void
    {
        $this->shopEnabled = false;
        $this->row(['source' => 'shop.test', 'source_reference_id' => 7, 'link' => 'https://shop.test/item/7']);

        $this->openAirport()->assertOk()->assertJsonCount(1, 'data.XP12');
        $this->artisan('fetch:scenery-updates')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(1, Scenery::count());
    }

    public function test_a_provider_never_takes_the_rows_of_another(): void
    {
        $link = 'https://shop.test/item/7';
        $theirs = $this->row(['source' => 'flightsim.to', 'source_reference_id' => 7, 'link' => $link]);
        $own = $this->row(['source' => 'shop.test', 'source_reference_id' => 7, 'link' => $link]);
        $otherSimulator = $this->row(['link' => $link], 'XP11');

        (new SceneryStore(app('shop')))->sync([$this->item('7')]);

        $this->assertSame('flightsim.to', $theirs->refresh()->source);
        $this->assertSame(1, (int) $own->refresh()->payware);
        $this->assertSame('manual', $otherSimulator->refresh()->source);
        $this->assertSame(3, Scenery::count());
    }

    public function test_the_provider_listed_first_wins_when_two_offer_the_same_scenery(): void
    {
        config(['app.fsaddoncompare_key' => 'secret']);
        $offer = ['link' => 'https://shop.test/buy', 'cheapestStore' => 'Shop', 'cheapestPrice' => ['EUR' => 5], 'payware' => true];
        $this->stock = [$this->item('7', ['simulators' => ['MSFS2020'], 'offer' => $offer])];
        Http::fake(['api.fsaddoncompare.com/*' => Http::response(['results' => [[
            'id' => 1, 'developer' => 'Someone', 'link' => 'https://fsaddoncompare.com/1', 'ratingAverage' => 4, 'simulatorVersions' => ['MSFS2020'],
            'prices' => [[
                'store' => 'Shop', 'link' => 'https://r.fsaddoncompare.com?url=https%3A%2F%2Fshop.test%2Fitem%2F7%2Fslug', 'isDeveloper' => true,
                'simulatorVersions' => ['MSFS2020'], 'currencyPrice' => ['EUR' => 4],
            ]],
        ]]])]);

        $this->openAirport()->assertOk()
            ->assertJsonCount(1, 'data.MSFS2020')
            ->assertJsonPath('data.MSFS2020.0.link', 'https://fsaddoncompare.com/1');
    }

    public function test_an_admins_edit_leaves_a_row_with_its_provider(): void
    {
        $row = $this->row(['link' => 'https://flightsim.to/addon/55/x', 'source' => 'flightsim.to', 'source_reference_id' => 55], 'MSFS2020');

        $this->actingAs(User::factory()->admin()->create())->post(route('scenery.update', $row), [
            'icao' => 'EDDM', 'developer' => 'Stored', 'link' => 'https://flightsim.to/addon/55/x', 'payware' => 0, 'published' => 0,
        ])->assertSessionHasNoErrors();

        $row->refresh();
        $this->assertSame(['flightsim.to', 55, 0], [$row->source, $row->source_reference_id, (int) $row->published]);
    }

    public function test_stored_rows_with_the_same_link_are_shown_once(): void
    {
        $this->shopEnabled = false;
        $this->row(['link' => 'https://flightsim.to/addon/55/x', 'source' => 'flightsim.to', 'source_reference_id' => 55], 'MSFS2020');
        $this->row(['link' => 'https://flightsim.to/file/55/old', 'source' => 'fsaddoncompare', 'source_reference_id' => 9001], 'MSFS2020');
        $this->row(['link' => 'https://flightsim.to/addon/55/x'], 'MSFS2024');
        $this->row(['link' => 'https://flightsim.to/addon/56/y'], 'MSFS2020');

        $this->openAirport()->assertOk()->assertJsonCount(2, 'data.MSFS2020')->assertJsonCount(1, 'data.MSFS2024');
    }

    public function test_the_migration_links_the_rows_already_there(): void
    {
        $linked = $this->row(['link' => 'https://de.flightsim.to/file/55/old-2020'], 'MSFS2020');
        $several = $this->row(['link' => "https://flightsim.to/addon/58\nhttps://flightsim.to/addon/60/x\n", 'source' => 'user_contribution'], 'MSFS2020');
        $others = [
            $this->row(['link' => 'https://flightsim.to/addon/56/x', 'payware' => true], 'MSFS2020'),
            $this->row(['link' => 'https://flightsim.to/addon/57/x', 'payware' => -1], 'MSFS2020'),
            $this->row(['link' => 'https://flightsim.to/addon/99999999999999999999999/x'], 'MSFS2020'),
            $this->row(['link' => 'https://example.com/addon/59'], 'MSFS2020'),
        ];

        (require database_path('migrations/2026_12_29_120000_link_sceneries_to_flightsim.php'))->up();

        $this->assertSame(['flightsim.to', 55], [$linked->refresh()->source, $linked->source_reference_id]);
        $this->assertSame(['flightsim.to', 58], [$several->refresh()->source, $several->source_reference_id]);
        foreach ($others as $row) {
            $this->assertSame('manual', $row->refresh()->source);
        }
    }

    public function test_removing_a_provider_deletes_its_sceneries_and_what_people_linked_to_it(): void
    {
        $this->shopEnabled = false;
        $fetched = $this->row(['source' => 'shop.test', 'source_reference_id' => 7, 'link' => 'https://shop.test/item/7']);
        $suggested = $this->row(['link' => 'https://shop.test/item/8', 'source' => 'shop.test', 'source_reference_id' => 8, 'suggested_by_user_id' => User::factory()->create()->id]);
        $kept = [
            $this->row(['link' => 'https://example.com/x']),
            $this->row(['source' => 'flightsim.to', 'source_reference_id' => 7, 'link' => 'https://flightsim.to/addon/7/x']),
            $this->row(['source' => 'shop.test', 'source_reference_id' => 9, 'link' => 'https://shop.test/item/9', 'payware' => -1]),
        ];

        $question = 'Delete 2 sceneries from shop.test, 1 of them suggested by users?';
        $this->artisan('cleanup:scenery-source', ['source' => 'shop.test'])->expectsConfirmation($question, 'no')->assertFailed();
        $this->assertSame(5, Scenery::count());

        $this->artisan('cleanup:scenery-source', ['source' => 'shop.test'])->expectsConfirmation($question, 'yes')->assertSuccessful();
        $this->assertModelMissing($fetched);
        $this->assertModelMissing($suggested);
        array_map($this->assertModelExists(...), $kept);
    }

    public function test_only_a_configured_provider_that_is_switched_off_can_be_removed(): void
    {
        $this->row(['link' => 'https://example.com/x']);
        $this->row(['source' => 'shop.test', 'source_reference_id' => 7, 'link' => 'https://shop.test/item/7']);

        foreach (['manual', 'shop.tset', 'shop.test'] as $source) {
            $this->artisan('cleanup:scenery-source', ['source' => $source, '--force' => true])->assertFailed();
        }

        $this->assertSame(2, Scenery::count());
    }

    public function test_links_to_the_same_scenery_compare_equal(): void
    {
        $this->assertSame('flightsim.to#1946', SceneryProviders::comparableLink('https://de.flightsim.to/file/1946/old'));
        $this->assertSame('flightsim.to#1946', SceneryProviders::comparableLink('https://flightsim.to/addon/1946/enbr-bergen'));
        $this->assertSame('contrail.shop/products/eddm', SceneryProviders::comparableLink('https://www.Contrail.shop/products/eddm/'));
        $this->assertSame('store.flightsim.to/product/efiv', SceneryProviders::comparableLink('https://store.flightsim.to/product/efiv'));
        $this->assertNull(SceneryProviders::comparableLink(null));
    }
}
