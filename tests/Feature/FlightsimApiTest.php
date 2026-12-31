<?php

namespace Tests\Feature;

use App\Models\Scenery;
use App\Models\SceneryDeveloper;
use App\Models\Simulator;
use App\Sceneries\AddonState;
use App\Sceneries\Providers\Flightsim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FlightsimApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.fsto_key' => 'secret']);
        Sleep::fake();
        Log::spy();
    }

    private function addon(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'title' => 'EDDM Munich ' . $id,
            'author' => ['name' => 'dev' . $id],
            'icao' => 'EDDM',
            'coordinates' => '48.3538, 11.7861',
            'simulator' => ['msfs2020', 'msfs2024'],
            'link' => 'https://flightsim.to/addon/' . $id . '/slug-' . $id,
        ], $overrides);
    }

    /**
     * @param  array<int, list<array>>  $pages  search results by page
     * @param  array<int, mixed>  $lookups  single addon responses by id
     */
    private function fakeApi(array $pages = [1 => []], array $lookups = [], mixed $search = null): void
    {
        Http::fake(function (Request $request) use ($pages, $lookups, $search) {
            if (str_contains($request->url(), 'fsaddoncompare.com')) {
                return Http::response(['results' => null]);
            }
            if (! str_starts_with($request->url(), Flightsim::SEARCH_URL)) {
                return $lookups[(int) basename($request->url())] ?? Http::response('', 500);
            }
            if ($search) {
                return $search();
            }

            return Http::response([
                'data' => $pages[(int) $this->queryOf($request)['page']],
                'meta' => ['total_pages' => count($pages)],
            ]);
        });
    }

    private function queryOf(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    private function searches(): int
    {
        return Http::recorded(fn (Request $request) => str_starts_with($request->url(), Flightsim::SEARCH_URL))->count();
    }

    private function openAirport(string $icao = 'EDDM')
    {
        return $this->postJson(route('api.airport.scenery'), ['airportIcao' => $icao]);
    }

    private function storedRow(int $addonId, array $attributes = []): Scenery
    {
        $developer = SceneryDeveloper::firstOrCreate(['icao' => 'EDDM', 'developer' => 'Stored'], ['airport_id' => $this->airports['EDDM']->id]);

        return Scenery::create(array_merge([
            'scenery_developer_id' => $developer->id,
            'simulator_id' => Simulator::where('shortened_name', 'MSFS2020')->value('id'),
            'link' => 'https://flightsim.to/addon/' . $addonId . '/slug',
            'payware' => false,
            'published' => true,
            'source' => 'flightsim.to',
            'source_reference_id' => $addonId,
        ], $attributes));
    }

    public function test_opening_an_airport_stores_and_shows_its_free_sceneries(): void
    {
        $this->fakeApi([1 => [$this->addon(1)]]);

        $this->openAirport()->assertOk()
            ->assertJsonPath('data.MSFS2020.0.developer', 'dev1')
            ->assertJsonPath('data.MSFS2024.0.payware', 0);

        $this->assertSame(2, Scenery::where('source', 'flightsim.to')->where('source_reference_id', 1)->count());
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), Flightsim::SEARCH_URL)
            && $request->hasHeader('Authorization', 'Bearer secret')
            && array_intersect_key($this->queryOf($request), array_flip(['q', 'pricing', 'category'])) == ['q' => 'EDDM', 'pricing' => 'free', 'category' => 'airports']
            && ! str_contains($this->queryOf($request)['subcategory'], 'helipads'));
    }

    public function test_an_airport_is_looked_up_once_a_day(): void
    {
        $this->fakeApi([1 => [$this->addon(1)]]);

        $this->openAirport();
        $this->openAirport('eddm');
        $this->assertSame(1, $this->searches());

        $this->travel(25)->hours();
        $this->openAirport();
        $this->assertSame(2, $this->searches());
        $this->assertSame(2, Scenery::count());
    }

    public function test_every_page_of_an_airport_is_read(): void
    {
        $this->fakeApi([1 => [$this->addon(1)], 2 => [$this->addon(2)]]);

        $this->openAirport();

        $this->assertEqualsCanonicalizing([1, 2], Scenery::distinct()->pluck('source_reference_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_the_visitor_does_not_wait_for_more_than_the_first_page(): void
    {
        $this->fakeApi([1 => [$this->addon(1)], 2 => [$this->addon(2)]]);

        $response = $this->openAirport()->assertOk()->assertJsonCount(1, 'data.MSFS2020');

        // Without its length, the browser would wait for the deferred pages anyway
        $response->assertHeader('Content-Length', (string) strlen($response->getContent()));
        $this->openAirport()->assertJsonCount(2, 'data.MSFS2020');
        $this->assertSame(2, $this->searches());
    }

    public function test_a_failed_later_page_is_tried_again(): void
    {
        $searches = 0;
        $this->fakeApi(search: function () use (&$searches) {
            return ++$searches === 2 ? Http::response('', 500) : Http::response(['data' => [$this->addon($searches)], 'meta' => ['total_pages' => 2]]);
        });

        $this->openAirport();
        $this->openAirport();
        $this->assertSame(4, $searches);

        $this->openAirport();
        $this->assertSame(4, $searches);
    }

    public function test_results_are_stored_at_the_airport_they_belong_to(): void
    {
        $this->fakeApi([1 => [
            $this->addon(1, ['icao' => 'NULL', 'title' => 'Munich Airport', 'coordinates' => null]),
            $this->addon(2, ['icao' => null, 'title' => 'EDDM Munich', 'coordinates' => null]),
            $this->addon(3, ['icao' => 'EDDF', 'title' => 'Frankfurt, goes well with EDDM']),
        ]]);

        $this->openAirport();

        $this->assertFalse(Scenery::where('source_reference_id', 1)->exists());
        $this->assertSame('EDDM', Scenery::where('source_reference_id', 2)->firstOrFail()->developer->icao);
        $this->assertSame('EDDF', Scenery::where('source_reference_id', 3)->firstOrFail()->developer->icao);
    }

    public function test_an_addon_only_its_coordinates_place_is_left_to_the_daily_update(): void
    {
        $this->fakeApi([1 => [$this->addon(1, ['icao' => null, 'title' => 'Munich Airport'])]]);

        $this->openAirport();
        $this->assertSame(0, Scenery::count());

        $this->artisan('fetch:scenery-updates')->assertSuccessful();
        $this->assertSame('EDDM', Scenery::where('source_reference_id', 1)->firstOrFail()->developer->icao);
    }

    public function test_failed_lookup_shows_stored_data_and_is_tried_again(): void
    {
        $this->storedRow(5);

        // Counted here, since Http::recorded() leaves out requests that threw
        $searches = 0;
        $this->fakeApi(search: function () use (&$searches) {
            return ++$searches === 1 ? Http::response('', 500) : throw new ConnectionException('timeout');
        });

        foreach (range(1, 3) as $attempt) {
            $this->openAirport()->assertOk()->assertJsonPath('data.MSFS2020.0.developer', 'Stored');
            $this->assertSame($attempt, $searches);
        }
    }

    public function test_used_up_allowance_sends_nothing_and_logs_once(): void
    {
        $this->storedRow(5);
        $this->fakeApi([1 => [$this->addon(1)]]);
        for ($i = 0; $i < Flightsim::SEARCHES_PER_MINUTE; $i++) {
            RateLimiter::hit('fsto-search');
        }

        $this->openAirport()->assertOk()->assertJsonPath('data.MSFS2020.0.developer', 'Stored');
        $this->openAirport('EDDF');

        $this->assertSame(0, $this->searches());
        Log::shouldHaveReceived('warning')->once();

        $this->travel(61)->seconds();
        $this->openAirport();
        $this->assertSame(1, $this->searches());
    }

    public function test_a_429_pauses_searches_until_retry_after(): void
    {
        $this->fakeApi(search: fn () => Http::response(['error' => 'Rate limit exceeded'], 429, ['Retry-After' => '30']));

        $this->openAirport();
        $this->openAirport('EDDF');
        $this->assertSame(1, $this->searches());
        Log::shouldHaveReceived('warning')->once();

        $this->travel(31)->seconds();
        $this->openAirport('EDDF');
        $this->assertSame(2, $this->searches());
    }

    public function test_without_a_key_the_api_is_never_asked(): void
    {
        config(['app.fsto_key' => '']);
        $this->fakeApi();

        $this->openAirport();
        $this->artisan('fetch:scenery-updates')->assertSuccessful();

        $this->assertSame(0, $this->searches());
    }

    public function test_daily_update_reads_every_page_and_places_by_coordinates(): void
    {
        $this->fakeApi([1 => [$this->addon(1)], 2 => [$this->addon(2, ['icao' => null, 'title' => 'Munich Airport'])]]);

        $this->artisan('fetch:scenery-updates')->assertSuccessful();

        $this->assertSame(4, Scenery::count());
        $this->assertSame('EDDM', Scenery::where('source_reference_id', 2)->firstOrFail()->developer->icao);
        Http::assertSent(fn (Request $request) => ($this->queryOf($request)['updated'] ?? null) === '2');
    }

    public function test_coordinates_are_read_in_both_forms_creators_use(): void
    {
        $this->fakeApi([1 => array_map(
            fn ($id, $coordinates) => $this->addon($id, ['icao' => null, 'title' => 'Munich Airport', 'coordinates' => $coordinates]),
            [1, 2, 3, 4, 5],
            ['48.3538,11.7861', '48°21\'14.1"N 11°47\'9.9"E', '48°21\'14.1"S 11°47\'9.9"E', '148.3538, 11.7861', 'Munich'],
        )]);

        $this->artisan('fetch:scenery-updates')->assertSuccessful();

        $this->assertEquals([1, 2], Scenery::orderBy('source_reference_id')->distinct()->pluck('source_reference_id')->all());
    }

    public function test_daily_update_keeps_what_it_got_when_a_page_fails(): void
    {
        $calls = 0;
        $this->fakeApi(search: function () use (&$calls) {
            return ++$calls === 1
                ? Http::response(['data' => [$this->addon(1)], 'meta' => ['total_pages' => 2]])
                : Http::response('', 500);
        });

        $this->artisan('fetch:scenery-updates')->assertFailed();

        $this->assertSame(2, Scenery::count());
    }

    public function test_mods_to_other_sceneries_are_left_out_by_their_title(): void
    {
        $titles = [
            'EDDM Patch', 'EDDM Workaround', 'EDDM Performance Mod', 'EDDM Tree removal', 'EDDM LightRemoval', 'FlyTampa EDDM fix',
            "Fly Tampa's EDDM", 'EDDM Dispatch Center', 'EDDM Tampa Bay Flyers',
        ];
        $this->fakeApi([1 => array_map(fn ($id, $title) => $this->addon($id, ['title' => $title]), range(1, 9), $titles)]);

        $this->openAirport()->assertOk()->assertJsonCount(2, 'data.MSFS2020');

        $this->assertEqualsCanonicalizing([8, 9], Scenery::distinct()->pluck('source_reference_id')->map(fn ($id) => (int) $id)->all());
    }

    #[DataProvider('titles')]
    public function test_titles_are_excluded_by_whole_words(string $title, bool $excluded): void
    {
        $this->fakeApi(lookups: [1 => Http::response(['id' => 1, 'title' => $title, 'is_payware' => false])]);

        $this->assertSame($excluded ? AddonState::Excluded : AddonState::Listed, (new Flightsim)->state('1'));
    }

    public static function titles(): array
    {
        $excluded = [
            'EDDM Workarounds', 'FLY-TAMPA EHAM', 'Fly Tampa EHAM', 'EDDM Light Enhancement', 'LHBP Lights Enhancements', 'EGNT Night Lighting Enhancements',
            'LFBO Lights Improvements', 'EDDM Lightning Mod', 'EGLL Terminal 4 Lighting Mod', 'EHAM Lights Mod', 'OMDB Enhancement Mod',
            'LOWW Parking Enhancements', 'EDDF Aircraft Hangar', 'EDDF Aerosoft Mod', 'LFLC temporary fix', 'EDDF Temporary Fixes', 'EDDK Tree Fix',
            'EBAW Apron Trees Fix', 'EHAM Schiphol radars', 'Taxiway-building fix for Schiphol', 'EHAM Apron lighting', 'EDDH brighter LED',
            'KJFK Jetway Control Fix', 'RJBB Jetway Logo Fix', 'RJTT GSE Addition', 'EPWA Ground textures',
        ];
        $kept = [
            'EDDM Munich Enhanced', 'MKJP Airport Lighting and Scenery Enhancement', 'EDDM Scenery Enhancement', 'EDVK Ultralight Flight School Enhancement',
            'Aerosoft EDDM', 'EHAM Schiphol', 'KNUQ Airship Hangar', 'EDDM Modern Terminal', 'KTPA Tampa',
        ];

        return array_merge(
            ...array_map(fn ($title) => [$title => [$title, true]], $excluded),
            ...array_map(fn ($title) => [$title => [$title, false]], $kept),
        );
    }

    public function test_an_excluded_addon_already_stored_is_removed_when_its_airport_is_opened(): void
    {
        $stored = $this->storedRow(1);
        $contributed = $this->storedRow(1, ['source' => 'user_contribution', 'source_reference_id' => null]);
        $bundled = $this->storedRow(2, ['payware' => -1]);
        $this->fakeApi([1 => [$this->addon(1, ['title' => 'EDDM Patch']), $this->addon(2, ['title' => 'EDDM Performance'])]]);

        $this->openAirport()->assertOk()->assertJsonCount(2, 'data.MSFS2020');

        $this->assertModelMissing($stored);
        $this->assertModelExists($contributed);
        $this->assertModelExists($bundled);
    }

    public function test_the_daily_update_removes_an_excluded_addon(): void
    {
        $updated = $this->storedRow(1);
        $rechecked = $this->storedRow(2);
        $this->fakeApi([1 => [$this->addon(1, ['title' => 'EDDM Patch'])]], [
            2 => Http::response(['id' => 2, 'title' => 'EDDM Tree Removal', 'is_payware' => false]),
        ]);

        $this->artisan('fetch:scenery-updates')->assertSuccessful();

        $this->assertModelMissing($updated);
        $this->assertModelMissing($rechecked);
    }

    public function test_recheck_removes_only_what_the_api_says_is_gone_or_paid(): void
    {
        $gone = $this->storedRow(11);
        $paid = $this->storedRow(12);
        $free = $this->storedRow(13);
        $erroring = $this->storedRow(14);
        $foreign404 = $this->storedRow(15);
        $contributedPaid = $this->storedRow(16, ['source' => 'user_contribution', 'source_reference_id' => null, 'payware' => true]);
        $bundled = $this->storedRow(18, ['payware' => -1]);
        $recent = $this->storedRow(17, ['source_checked_at' => now()->subHour()]);
        $this->fakeApi(lookups: [
            11 => Http::response(['error' => 'Addon not found'], 404),
            12 => Http::response(['id' => 12, 'is_payware' => true]),
            13 => Http::response(['id' => 13, 'is_payware' => false]),
            14 => Http::response('', 500),
            15 => Http::response('<html>404</html>', 404),
            16 => Http::response(['id' => 16, 'is_payware' => true]),
            17 => Http::response(['error' => 'Addon not found'], 404),
            18 => Http::response(['error' => 'Addon not found'], 404),
        ]);

        $this->artisan('fetch:scenery-updates')->assertSuccessful();

        $this->assertModelMissing($gone);
        $this->assertModelMissing($paid);
        foreach ([$free, $erroring, $foreign404, $contributedPaid, $bundled, $recent] as $kept) {
            $this->assertModelExists($kept);
        }
        $this->assertNotNull($free->refresh()->source_checked_at);
    }

    public function test_recheck_stops_at_a_429_and_when_the_api_keeps_failing(): void
    {
        foreach (range(21, 28) as $id) {
            $this->storedRow($id);
        }
        $lookups = fn () => Http::recorded(fn (Request $request) => preg_match('~/addon/\d+$~', $request->url()))->count();

        $this->fakeApi(lookups: [21 => Http::response([], 429)]);
        $this->artisan('fetch:scenery-updates');
        $this->assertSame(1, $lookups());

        Http::swap(new Factory);
        $this->fakeApi();
        $this->artisan('fetch:scenery-updates');
        $this->assertSame(5, $lookups());
        $this->assertSame(8, Scenery::count());
    }
}
