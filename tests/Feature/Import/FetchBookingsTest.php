<?php

namespace Tests\Feature\Import;

use App\Models\AirportScore;
use App\Models\Booking;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

class FetchBookingsTest extends ImportTestCase
{
    public function test_the_bookings_of_the_next_24_hours_are_stored_and_scored(): void
    {
        $this->fetch([
            $this->booking(1, 'EGLL_TWR', 2, 4),
            $this->booking(2, 'EGLL_APP', -1, 1),
            $this->booking(3, 'EDDF_TWR', 24, 26),
            $this->booking(4, 'EDDM_TWR', 25, 26),
            $this->booking(5, 'EHAM_TWR', -3, 0),
            $this->booking(6, 'EGLL_CTR', 2, 4),
            $this->booking(7, 'ZZZZ_TWR', 2, 4),
        ]);

        $this->assertEqualsCanonicalizing([1, 2, 3], Booking::pluck('vatsim_booking_id')->all());

        $score = $this->scores('EGLL', AirportScore::SOURCE_BOOKING)->first(fn ($score) => $score->data['callsign'] === 'EGLL_TWR');
        $this->assertSame(['VATSIM_ATC', 'TWR'], [$score->reason, $score->data['facility']]);
        $this->assertTrue($score->valid_from->equalTo(now()->addHours(2)));
        $this->assertTrue($score->valid_to->equalTo(now()->addHours(4)));
        $this->assertSame(3, AirportScore::where('source', AirportScore::SOURCE_BOOKING)->count());
    }

    public function test_a_moved_or_cancelled_booking_follows_and_other_scores_are_kept(): void
    {
        $live = $this->seedScore('EGLL', AirportScore::SOURCE_VATSIM, 'VATSIM_ATC');
        $this->fetch([$this->booking(1, 'EGLL_TWR', 2, 4), $this->booking(2, 'EDDF_TWR', 2, 4)]);

        $this->fetch([$this->booking(1, 'EGLL_TWR', 5, 6)]);

        $this->assertSame([1], Booking::pluck('vatsim_booking_id')->all());
        $this->assertTrue($this->scores('EGLL', AirportScore::SOURCE_BOOKING)->sole()->valid_from->equalTo(now()->addHours(5)));
        $this->assertCount(0, $this->scores('EDDF', AirportScore::SOURCE_BOOKING));
        $this->assertModelExists($live);
    }

    private function fetch(array $bookings): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['atc-bookings.vatsim.net/*' => Http::response($bookings)]);

        $this->artisan('fetch:bookings')->assertSuccessful();
    }

    /** The API's times carry no timezone; they are UTC */
    private function booking(int $id, string $callsign, int $startHours, int $endHours): array
    {
        return [
            'id' => $id,
            'callsign' => $callsign,
            'start' => now()->utc()->addHours($startHours)->format('Y-m-d H:i:s'),
            'end' => now()->utc()->addHours($endHours)->format('Y-m-d H:i:s'),
        ];
    }
}
