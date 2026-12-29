<?php

namespace Tests\Feature;

use App\Models\Airport;
use App\Models\Scenery;
use App\Models\SceneryDeveloper;
use App\Models\Simulator;
use App\Models\User;
use App\Sceneries\Providers\Flightsim;
use App\Sceneries\SceneryItem;
use App\Sceneries\SceneryStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MatanYadaev\EloquentSpatial\Enums\Srid;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Tests\TestCase;

class SceneryStoreTest extends TestCase
{
    use RefreshDatabase;

    private int $msfs2020;

    private int $msfs2024;

    protected function setUp(): void
    {
        parent::setUp();

        $this->msfs2020 = Simulator::where('shortened_name', 'MSFS2020')->value('id');
        $this->msfs2024 = Simulator::where('shortened_name', 'MSFS2024')->value('id');
    }

    private function item(int $id, string $title, float $lat, float $lon, array $overrides = []): SceneryItem
    {
        return new SceneryItem(...array_merge([
            'reference' => (string) $id,
            'developer' => 'dev' . $id,
            'link' => 'https://flightsim.to/addon/' . $id . '/slug-' . $id,
            'payware' => false,
            'simulators' => ['MSFS2020', 'MSFS2024'],
            'title' => $title,
            'latitude' => $lat,
            'longitude' => $lon,
        ], $overrides));
    }

    private function bergen(int $id, array $overrides = []): SceneryItem
    {
        return $this->item($id, 'ENBR Bergen', 60.29, 5.22, $overrides);
    }

    private function sync(SceneryItem ...$items): SceneryStore
    {
        $store = new SceneryStore(new Flightsim);
        $store->sync($items);

        return $store;
    }

    private function existingRow(int $simulatorId, int $addonId, array $attributes = []): Scenery
    {
        $developer = SceneryDeveloper::firstOrCreate(
            ['icao' => 'ENBR', 'developer' => 'WombiiActual'],
            ['airport_id' => Airport::where('icao', 'ENBR')->value('id')],
        );

        return Scenery::create(array_merge([
            'scenery_developer_id' => $developer->id,
            'simulator_id' => $simulatorId,
            'link' => 'https://flightsim.to/addon/' . $addonId . '/slug-' . $addonId,
            'payware' => false,
            'published' => true,
            'source' => 'flightsim.to',
            'source_reference_id' => $addonId,
        ], $attributes));
    }

    private function icaoOf(int $addonId): ?string
    {
        return Scenery::where('source_reference_id', $addonId)->first()?->developer->icao;
    }

    public function test_new_item_creates_its_developer_and_one_row_per_simulator(): void
    {
        $this->sync($this->item(1001, 'EDDM Munich Enhanced', 48.36, 11.79));

        $developer = SceneryDeveloper::where('icao', 'EDDM')->where('developer', 'dev1001')->firstOrFail();
        $this->assertSame($this->airports['EDDM']->id, $developer->airport_id);
        $rows = Scenery::where('scenery_developer_id', $developer->id)->get();
        $this->assertEqualsCanonicalizing([$this->msfs2020, $this->msfs2024], $rows->pluck('simulator_id')->all());
        foreach ($rows as $row) {
            $this->assertSame(['flightsim.to', 1001], [$row->source, (int) $row->source_reference_id]);
            $this->assertTrue((bool) $row->published);
            $this->assertNotNull($row->source_checked_at);
        }
    }

    public function test_items_are_placed_by_code_then_title_and_skipped_when_unmatched(): void
    {
        $store = $this->sync(
            $this->bergen(1, ['icao' => 'enso']),
            $this->bergen(2, ['icao' => 'ZZZZ']),
            // ENGM is ~170 nm from these coordinates: a stray token, not this scenery's airport
            $this->item(3, 'ENGM style terminal at ENBR', 60.29, 5.22),
            $this->item(4, 'Somewhere in the ocean', 10.0, -30.0),
        );

        $this->assertSame(['ENSO', 'ENBR', 'ENBR', null], array_map($this->icaoOf(...), [1, 2, 3, 4]));
        $this->assertSame([4 => 'Somewhere in the ocean'], $store->unresolved);
    }

    public function test_item_at_an_airport_with_a_local_ident_attaches_to_it(): void
    {
        Airport::create([
            'icao' => '09J', 'local_code' => '09J', 'name' => 'Jekyll Island Airport', 'type' => 'small_airport',
            'latitude_deg' => 31.0745, 'longitude_deg' => -81.4278, 'continent' => 'NA', 'iso_country' => 'US', 'iso_region' => 'US-GA',
            'municipality' => 'Jekyll Island', 'elevation_ft' => 11, 'scheduled_service' => 'no', 'w2f_has_open_runway' => true, 'w2f_airforcebase' => false,
            'coordinates' => new Point(31.0745, -81.4278, Srid::WGS84->value),
        ]);

        $this->sync($this->item(2004, 'Jekyll Island Airport', 31.0760, -81.4270, ['icao' => '09J']));

        $this->assertSame('09J', $this->icaoOf(2004));
    }

    public function test_rows_entered_by_people_keep_their_developer_and_suggester(): void
    {
        $user = User::factory()->create();
        $row = $this->existingRow($this->msfs2020, 1946, [
            'suggested_by_user_id' => $user->id, 'link' => 'https://de.flightsim.to/file/1946/old-slug',
        ]);

        $this->sync($this->bergen(1946, ['simulators' => ['MSFS2020'], 'developer' => 'SomeoneElse']));

        $row->refresh();
        $this->assertSame(['flightsim.to', 1946, $user->id], [$row->source, (int) $row->source_reference_id, $row->suggested_by_user_id]);
        $this->assertSame('https://flightsim.to/addon/1946/slug-1946', $row->link);
        $this->assertSame(1, Scenery::count());
        $this->assertFalse(SceneryDeveloper::where('developer', 'SomeoneElse')->exists());
    }

    public function test_newly_compatible_simulator_is_added_and_inherits_hidden_state(): void
    {
        $row = $this->existingRow($this->msfs2020, 1946, ['published' => false]);

        $this->sync($this->bergen(1946));

        $added = Scenery::where('simulator_id', $this->msfs2024)->firstOrFail();
        $this->assertSame($row->scenery_developer_id, $added->scenery_developer_id);
        $this->assertFalse((bool) $added->published);
        $this->assertFalse((bool) $row->refresh()->published);
    }

    public function test_dropped_simulators_and_duplicates_are_deleted(): void
    {
        $this->existingRow($this->msfs2020, 1946);
        $this->existingRow($this->msfs2024, 1946, ['published' => false]);
        $kept = $this->existingRow($this->msfs2024, 1946);

        $this->sync($this->bergen(1946, ['simulators' => ['MSFS2024']]));

        $this->assertSame([$kept->id], Scenery::pluck('id')->all());
    }

    public function test_payware_follows_the_provider_except_for_scenery_bundled_with_the_simulator(): void
    {
        $nowFree = $this->existingRow($this->msfs2020, 2001, ['payware' => true]);
        $bundled = $this->existingRow($this->msfs2020, 2002, ['payware' => -1]);

        $this->sync($this->bergen(2001, ['simulators' => ['MSFS2020']]), $this->bergen(2002, ['simulators' => ['MSFS2020']]));

        $this->assertSame(0, (int) $nowFree->refresh()->payware);
        $this->assertSame(-1, (int) $bundled->refresh()->payware);
    }

    public function test_unknown_simulators_create_nothing_and_leave_existing_rows_alone(): void
    {
        $row = $this->existingRow($this->msfs2020, 1946);

        $this->sync($this->bergen(1946, ['simulators' => null]), $this->bergen(1007, ['simulators' => null]));

        $this->assertSame([$row->id], Scenery::pluck('id')->all());
    }

    public function test_second_sync_changes_nothing(): void
    {
        $this->existingRow($this->msfs2020, 1946);
        $items = [$this->bergen(1946), $this->item(1001, 'EDDM Munich', 48.36, 11.79)];
        $state = fn () => Scenery::orderBy('id')->get(['id', 'simulator_id', 'link', 'source', 'source_reference_id', 'updated_at'])->toArray();

        $this->sync(...$items);
        $before = $state();
        $this->travel(1)->minutes();
        $this->sync(...$items);

        $this->assertSame($before, $state());
        $this->assertSame(1, SceneryDeveloper::where('developer', 'dev1001')->count());
    }
}
