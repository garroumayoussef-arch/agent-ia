<?php

namespace Tests\Feature;

use App\Services\VtcRoadRouting;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VtcRoadRoutingTest extends TestCase
{
    public function test_route_uses_both_addresses_and_returns_road_distance(): void
    {
        config(['services.tomtom.key' => 'fake-key']);
        Http::fakeSequence()
            ->push(['results' => [['position' => ['lat' => 48.94, 'lon' => 2.46]]]])
            ->push(['results' => [['position' => ['lat' => 49.01, 'lon' => 2.55], 'poi' => ['name' => 'Aéroport CDG Terminal 1']]]])
            ->push(['routes' => [['summary' => ['lengthInMeters' => 17234]]]]);
        $this->assertSame(17234, app(VtcRoadRouting::class)->distance('Hôtel de ville du Blanc-Mesnil', 'Aéroport CDG Terminal 1'));
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'Hôtel de ville du Blanc-Mesnil'));
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'Aéroport CDG Terminal 1'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '48.94,2.46:49.01,2.55'));
    }

    public function test_missing_key_and_wrong_terminal_are_unavailable(): void
    {
        config(['services.tomtom.key' => null]);
        Http::fake();
        $this->assertNull(app(VtcRoadRouting::class)->distance('Départ', 'CDG Terminal 1'));
        Http::assertNothingSent();
        config(['services.tomtom.key' => 'fake-key']);
        Http::fakeSequence()->push(['results' => [['position' => ['lat' => 48, 'lon' => 2]]]])
            ->push(['results' => [['position' => ['lat' => 49, 'lon' => 2], 'poi' => ['name' => 'CDG Terminal 2']]]]);
        $this->assertNull(app(VtcRoadRouting::class)->distance('Départ', 'CDG Terminal 1'));
    }
}
