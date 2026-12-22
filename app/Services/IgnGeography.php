<?php

namespace App\Services;

use Closure;
use GuzzleHttp\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

final class IgnGeography
{
    private ?Closure $transport = null;

    public static function enabled(): bool
    {
        return config('services.maps_provider') === 'ign'
            && ! app()->environment('demo')
            && (! config('simulation.enabled') || config('simulation.allow_external_apis'));
    }

    /** Keep the existing address-selection contract, including server-side revalidation. */
    public function features(string $query, bool $autocomplete): array
    {
        $data = $this->request('geocodage/search', [
            'q' => trim($query), 'index' => 'address', 'limit' => 5,
            'autocomplete' => $autocomplete ? 1 : 0,
        ], 25);
        if (! is_array($data['features'] ?? null)) {
            throw new UnexpectedValueException('Réponse de géocodage invalide.');
        }

        $features = [];
        foreach ($data['features'] as $item) {
            $p = $item['properties'] ?? [];
            $coords = $item['geometry']['coordinates'] ?? [];
            if (! is_string($p['id'] ?? null) || ! preg_match('/^[a-zA-Z0-9_-]+$/D', $p['id'])
                || ! is_string($p['label'] ?? null) || ! is_string($p['city'] ?? null)
                || ! is_numeric($coords[0] ?? null) || ! is_numeric($coords[1] ?? null)
                || abs($coords[0]) > 180 || abs($coords[1]) > 90 || ($coords[0] == 0 && $coords[1] == 0)) {
                continue;
            }
            $type = match ($p['type'] ?? null) {
                'housenumber', 'street', 'locality' => 'address',
                'municipality' => 'place',
                default => null,
            };
            if ($type === null) {
                continue;
            }
            // A neighbouring house or a street centroid is not the requested house.
            if (! $autocomplete && preg_match('/^\s*(\d{1,4})\b/u', $query, $number)
                && (! preg_match('/^(\d+)/', $p['housenumber'] ?? '', $match) || $match[1] !== $number[1])) {
                continue;
            }
            $features[] = [
                'id' => $type.'.ign_'.$p['id'], 'place_type' => [$type], 'place_name' => $p['label'],
                'text' => $p['name'] ?? '', 'center' => $coords, 'relevance' => $p['score'] ?? null,
                'context' => [
                    ['id' => 'postcode.ign', 'text' => $p['postcode'] ?? ''],
                    ['id' => 'place.ign', 'text' => $p['city']],
                ],
            ];
        }

        return $features;
    }

    /** @param list<array{lat:float,lng:float}> $points */
    public function route(array $points, bool $fresh = false): array
    {
        $coordinates = array_map(fn (array $point) => sprintf('%F,%F', $point['lng'], $point['lat']), $points);
        $start = array_shift($coordinates);
        $end = array_pop($coordinates);
        if (! $start || ! $end) {
            throw new UnexpectedValueException('Trajet incomplet.');
        }
        $params = [
            'resource' => 'bdtopo-osrm', 'profile' => 'car', 'optimization' => 'fastest',
            'start' => $start, 'end' => $end, 'getSteps' => 'false',
            'distanceUnit' => 'meter', 'timeUnit' => 'second', 'crs' => 'EPSG:4326',
        ];
        if ($coordinates) {
            $params['intermediates'] = implode('|', $coordinates);
        }

        $fetch = function () use ($params, $points): array {
            $data = $this->request('navigation/itineraire', $params, 115);
            $legs = $data['portions'] ?? null;
            if (! is_array($legs) || count($legs) !== count($points) - 1) {
                throw new UnexpectedValueException('Étapes du trajet incomplètes.');
            }
            $metric = static function ($part): array {
                if (! is_numeric($part['distance'] ?? null) || ! is_numeric($part['duration'] ?? null)
                    || $part['distance'] < 0 || $part['duration'] < 0) {
                    throw new UnexpectedValueException('Mesures du trajet invalides.');
                }

                return ['distance' => (float) $part['distance'], 'duration' => (float) $part['duration']];
            };

            return [...$metric($data), 'legs' => array_map($metric, $legs)];
        };

        return $fresh ? $fetch() : Cache::remember('ign:route:v1:'.hash('sha256', serialize($params)), 21600, $fetch);
    }

    private function request(string $path, array $params, int $spacingMs): array
    {
        if (! self::enabled()) {
            throw new UnexpectedValueException('Service désactivé.');
        }
        // Share request slots between PHP-FPM and queues on this VPS. Never lock during HTTP.
        $cache = Cache::store(app()->environment('testing') ? 'array' : 'file');
        $key = 'ign:next:'.$path;
        $delay = $cache->lock($key.':lock', 2)->block(2, function () use ($cache, $key, $spacingMs) {
            $now = (int) (microtime(true) * 1000);
            $slot = max($now, (int) $cache->get($key));
            if ($slot - $now > 2000) {
                throw new UnexpectedValueException('Service de cartographie occupé.');
            }
            $cache->put($key, $slot + $spacingMs, 4);

            return $slot - $now;
        });
        usleep($delay * 1000);

        // Reuse TLS connections within this request/job, not Laravel's request state.
        $this->transport ??= Closure::fromCallable(Utils::chooseHandler());

        return Http::acceptJson()->setHandler($this->transport)->withoutRedirecting()->connectTimeout(3)->timeout(8)
            ->get('https://data.geopf.fr/'.$path, $params)->throw()->json();
    }
}
