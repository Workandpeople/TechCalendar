<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class MapboxDrivingRouteService
{
    private const SAFETY_MARGIN_PERCENT = 15;
    private const MINIMUM_SAFETY_MARGIN_MINUTES = 10;

    /**
     * @var array<string, array{distance_km: float, duration_minutes: int, source: string}>
     */
    private array $routeCache = [];

    public function estimate(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $cacheKey = $this->cacheKey($fromLat, $fromLng, $toLat, $toLng);

        if (isset($this->routeCache[$cacheKey])) {
            return $this->routeCache[$cacheKey];
        }

        $fallbackDistanceKm = $this->haversine($fromLat, $fromLng, $toLat, $toLng);
        $fallbackDurationMinutes = $this->fallbackDurationMinutes($fallbackDistanceKm);
        $token = (string) config('services.mapbox.token');

        try {
            $route = null;
            if (IgnGeography::enabled()) {
                $route = app(IgnGeography::class)->route([
                    ['lat' => $fromLat, 'lng' => $fromLng],
                    ['lat' => $toLat, 'lng' => $toLng],
                ]);
            } elseif ($token !== '') {
                $url = sprintf('https://api.mapbox.com/directions/v5/mapbox/driving/%F,%F;%F,%F', $fromLng, $fromLat, $toLng, $toLat);
                $route = Http::timeout(8)->get($url, [
                    'access_token' => $token, 'geometries' => 'geojson', 'overview' => 'false',
                ])->throw()->json('routes.0');
            }
            if (is_numeric($route['distance'] ?? null) && is_numeric($route['duration'] ?? null)) {
                return $this->routeCache[$cacheKey] = [
                    'distance_km' => round(((float) $route['distance']) / 1000, 1),
                    'duration_minutes' => $this->withSafetyMargin(max(1, (int) ceil(((float) $route['duration']) / 60))),
                    'source' => IgnGeography::enabled() ? 'ign' : 'mapbox',
                ];
            }
        } catch (\Throwable) {
            // Keep the conservative local estimate when routing is unavailable.
        }

        return $this->routeCache[$cacheKey] = [
            'distance_km' => round($fallbackDistanceKm, 1),
            'duration_minutes' => $this->withSafetyMargin($fallbackDurationMinutes),
            'source' => 'fallback',
        ];
    }

    private function cacheKey(float $fromLat, float $fromLng, float $toLat, float $toLng): string
    {
        return implode(':', [
            round($fromLat, 5),
            round($fromLng, 5),
            round($toLat, 5),
            round($toLng, 5),
        ]);
    }

    private function fallbackDurationMinutes(float $distanceKm): int
    {
        return max(1, (int) ceil(($distanceKm / 65) * 60));
    }

    private function withSafetyMargin(int $durationMinutes): int
    {
        $percentMargin = (int) ceil($durationMinutes * (self::SAFETY_MARGIN_PERCENT / 100));
        $marginMinutes = max(self::MINIMUM_SAFETY_MARGIN_MINUTES, $percentMargin);

        return $durationMinutes + $marginMinutes;
    }

    private function haversine(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        $earthRadiusKm = 6371;
        $latDelta = deg2rad($toLat - $fromLat);
        $lngDelta = deg2rad($toLng - $fromLng);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($fromLat)) * cos(deg2rad($toLat)) * sin($lngDelta / 2) ** 2;

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
