<?php

namespace Tests\Unit;

use App\Models\Metar;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class MetarTest extends TestCase
{
    #[TestWith(['M1/4SM', true])]
    #[TestWith(['1/2SM', true])]
    #[TestWith(['1 1/2SM', true])]
    #[TestWith(['2 1/2SM', true])]
    #[TestWith(['3SM', true])]
    #[TestWith(['4SM', false])]
    #[TestWith(['10SM', false])]
    public function test_visibility_in_statute_miles_reads_fractions(string $visibility, bool $below): void
    {
        $metar = new Metar(['metar' => "102000Z 24018KT {$visibility} SCT020 M04/M05 A2931 RMK SLP933"]);

        $this->assertSame($below, $metar->sightBelow(5000));
        $this->assertSame(! $below, $metar->sightAtAbove(5000));
    }

    #[TestWith(['R17/0275', true])]
    #[TestWith(['R17/0275N', true])]
    #[TestWith(['R17/M0050N', true])]
    #[TestWith(['R17/0275U', true])]
    #[TestWith(['R17/0275D', true])]
    #[TestWith(['R17/1900N', false])]
    #[TestWith(['R35/0275N', false])]
    public function test_rvr_is_read_with_any_tendency(string $rvr, bool $below): void
    {
        $metar = new Metar(['metar' => "102030Z 12002KT 0200 {$rvr} FZFG BKN002 M00/M00 Q1014 NOSIG"]);

        $this->assertSame($below, $metar->rvrAtBelow('17', 700));
    }
}
