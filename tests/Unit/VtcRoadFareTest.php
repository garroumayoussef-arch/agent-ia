<?php

namespace Tests\Unit;

use App\Support\VtcRoadFare;
use PHPUnit\Framework\TestCase;

class VtcRoadFareTest extends TestCase
{
    public function test_twenty_kilometers_cost_forty_euros_before_discount(): void
    {
        $this->assertSame(4000, VtcRoadFare::centsFromMeters(20000));
    }

    public function test_negative_distance_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        VtcRoadFare::centsFromMeters(-1);
    }
}
