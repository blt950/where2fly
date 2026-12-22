<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class RunwayHeadingTest extends TestCase
{
    #[TestWith(['18', 180.0])]
    #[TestWith(['18L', 180.0])]
    #[TestWith(['09R', 90.0])]
    #[TestWith(['9', 90.0])]
    #[TestWith(['9L', 90.0])]
    #[TestWith(['36C', 360.0])]
    #[TestWith(['143', 143.0])]
    #[TestWith(['032', 32.0])]
    #[TestWith(['H1', 0.0])]
    public function test_a_runway_name_gives_its_heading(string $ident, float $heading): void
    {
        $this->assertSame($heading, rwyIdentToHeading($ident));
    }
}
