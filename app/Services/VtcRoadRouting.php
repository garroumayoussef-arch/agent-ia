<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class VtcRoadRouting
{
    public function distance(string $pickup, string $destination): ?int
    {
        $key = config('services.tomtom.key');
        if (blank($key) || blank($pickup) || blank($destination)) return null;

        try {
            $points = [];
            foreach ([$pickup, $destination] as $address) {
                $response = Http::timeout(8)->get('https://api.tomtom.com/search/2/search/'.rawurlencode(trim($address)).'.json', [
                    'key' => $key, 'countrySet' => 'FR', 'limit' => 1,
                ])->throw()->json('results.0');
                // A request naming a terminal must never silently resolve to another terminal.
                if (preg_match('/terminal\s*([0-9]+)/iu', $address, $match)
                    && ! preg_match('/terminal\s*'.preg_quote($match[1], '/').'(?![0-9])/iu', ($response['poi']['name'] ?? '').' '.($response['address']['freeformAddress'] ?? ''))) return null;
                $lat = $response['position']['lat'] ?? null;
                $lon = $response['position']['lon'] ?? null;
                if (! is_numeric($lat) || ! is_numeric($lon) || abs((float) $lat) > 90 || abs((float) $lon) > 180) return null;
                $points[] = (float) $lat.','.(float) $lon;
            }
            $meters = Http::timeout(8)->get('https://api.tomtom.com/routing/1/calculateRoute/'.implode(':', $points).'/json', [
                'key' => $key, 'routeType' => 'fastest', 'travelMode' => 'car',
            ])->throw()->json('routes.0.summary.lengthInMeters');
            return is_numeric($meters) && $meters > 0 ? (int) $meters : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
