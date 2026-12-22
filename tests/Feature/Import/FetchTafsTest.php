<?php

namespace Tests\Feature\Import;

use App\Models\AirportScore;
use App\Models\Taf;
use Carbon\Carbon;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

class FetchTafsTest extends ImportTestCase
{
    private const WINDY = '<wind_speed_kt>20</wind_speed_kt>';

    private const FOG = '<wx_string>FG</wx_string>';

    public function test_each_period_scores_with_the_weight_of_its_certainty(): void
    {
        $this->fetch($this->taf('EGLL', now(), [
            $this->period(1, 7, self::WINDY),
            $this->period(2, 4, self::FOG, 'TEMPO'),
            $this->period(3, 5, '<wx_string>+SN</wx_string>', 'PROB', 30),
            $this->period(4, 6, '<wx_string>TS</wx_string>', 'TEMPO', 40),
        ]));

        $scores = $this->scores('EGLL', AirportScore::SOURCE_TAF)->keyBy('reason');
        $this->assertEqualsCanonicalizing(['METAR_WINDY', 'METAR_FOGGY', 'METAR_HEAVY_SNOW', 'METAR_THUNDERSTORM'], $scores->keys()->all());

        $this->assertEquals(1, $scores['METAR_WINDY']->score);
        $this->assertNull($scores['METAR_WINDY']->data);
        $this->assertTrue($scores['METAR_WINDY']->valid_from->equalTo(now()->addHours(1)));
        $this->assertTrue($scores['METAR_WINDY']->valid_to->equalTo(now()->addHours(7)));

        $this->assertEquals(AirportScore::forecastWeight(null, true), $scores['METAR_FOGGY']->score);
        $this->assertSame(['tempo' => true], $scores['METAR_FOGGY']->data);
        $this->assertEquals(AirportScore::forecastWeight(30, false), $scores['METAR_HEAVY_SNOW']->score);
        $this->assertSame(['probability' => 30], $scores['METAR_HEAVY_SNOW']->data);
        $this->assertEquals(AirportScore::forecastWeight(40, true), $scores['METAR_THUNDERSTORM']->score);
        $this->assertEquals(['probability' => 40, 'tempo' => true], $scores['METAR_THUNDERSTORM']->data);
    }

    public function test_an_amendment_replaces_the_taf_and_its_scores(): void
    {
        $bulletin = now()->subHour();
        $this->fetch($this->taf('EGLL', now()->subHour(), [$this->period(1, 7, self::WINDY)], $bulletin));

        // Amendments keep the bulletin time: only the issue time moves
        $this->fetch($this->taf('EGLL', now(), [$this->period(1, 7, self::FOG)], $bulletin, 'TAF AMD EGLL amended'));

        $taf = Taf::where('airport_id', $this->airportId('EGLL'))->sole();
        $this->assertSame('amended', $taf->raw_text);
        $this->assertSame(1, $taf->forecasts()->count());
        $this->assertSame(['METAR_FOGGY'], $this->scores('EGLL', AirportScore::SOURCE_TAF)->pluck('reason')->all());
    }

    public function test_a_taf_that_was_not_reissued_is_left_alone(): void
    {
        $taf = $this->taf('EGLL', now()->subHour(), [$this->period(1, 7, self::WINDY)]);
        $this->fetch($taf);
        $ids = [Taf::sole()->id, $this->scores('EGLL', AirportScore::SOURCE_TAF)->sole()->id];

        $this->fetch($taf);

        $this->assertSame($ids, [Taf::sole()->id, $this->scores('EGLL', AirportScore::SOURCE_TAF)->sole()->id]);
    }

    public function test_the_newest_issue_in_the_file_wins(): void
    {
        $this->fetch(
            $this->taf('EGLL', now(), [$this->period(1, 7, self::FOG)], raw: 'TAF EGLL new'),
            $this->taf('EGLL', now()->subHours(6), [$this->period(1, 7, self::WINDY)], raw: 'TAF EGLL old'),
        );

        $this->assertSame('new', Taf::sole()->raw_text);
    }

    public function test_what_has_run_out_is_removed_and_other_scores_are_kept(): void
    {
        $this->fetch(
            $this->taf('EGLL', now()->subHour(), [$this->period(-1, 1, self::WINDY), $this->period(1, 7, self::FOG)]),
            $this->taf('EHAM', now()->subHour(), [$this->period(-1, 1, self::WINDY)]),
        );
        $metar = $this->seedScore('EGLL', AirportScore::SOURCE_METAR);

        $this->travel(2)->hours();
        $this->fetch($this->taf('EDDF', now(), [$this->period(1, 7, self::WINDY)]));

        $this->assertSame(['METAR_FOGGY'], $this->scores('EGLL', AirportScore::SOURCE_TAF)->pluck('reason')->all());
        $this->assertCount(0, $this->scores('EHAM', AirportScore::SOURCE_TAF));
        $this->assertFalse(Taf::where('airport_id', $this->airportId('EHAM'))->exists());
        $this->assertModelExists($metar);
    }

    private function fetch(string ...$nodes): void
    {
        // A second fake for the same URL would never be reached, so the factory starts over
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['aviationweather.gov/*' => Http::response(self::gzXml(implode('', $nodes)))]);

        $this->artisan('fetch:tafs')->assertSuccessful();
    }

    private function taf(string $icao, Carbon $issued, array $periods, ?Carbon $bulletin = null, ?string $raw = null): string
    {
        return '<TAF><raw_text>' . ($raw ?? "TAF {$icao} 041100Z") . "</raw_text><station_id>{$icao}</station_id>"
            . '<issue_time>' . $issued->toIso8601ZuluString() . '</issue_time>'
            . '<bulletin_time>' . ($bulletin ?? $issued)->toIso8601ZuluString() . '</bulletin_time>'
            . implode('', $periods) . '</TAF>';
    }

    private function period(int $fromHours, int $toHours, string $weather, ?string $change = null, ?int $probability = null): string
    {
        return '<forecast><fcst_time_from>' . now()->addHours($fromHours)->toIso8601ZuluString() . '</fcst_time_from>'
            . '<fcst_time_to>' . now()->addHours($toHours)->toIso8601ZuluString() . '</fcst_time_to>'
            . ($change ? "<change_indicator>{$change}</change_indicator>" : '')
            . ($probability ? "<probability>{$probability}</probability>" : '')
            . $weather . '</forecast>';
    }
}
