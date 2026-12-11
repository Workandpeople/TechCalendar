<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;

final class PlanningCounterPerformance
{
    public const ATTRIBUTE = 'crm.performance.planning-counter';

    public const LABELS = [
        'hit' => 'Cache utilisé',
        'miss' => 'Cache absent ou expiré',
        'forced' => 'Recalcul demandé',
        'error' => 'Erreur de lecture du cache',
    ];

    private ?string $cache = null;

    private bool $writeFailed = false;

    private array $timings = [];

    public static function track(string $phase, Closure $work): mixed
    {
        $measurement = self::current();
        if ($measurement === null) {
            return $work();
        }

        $start = hrtime(true);
        $sqlBefore = $phase === 'counter' ? self::sqlTime() : null;
        try {
            return $work();
        } finally {
            $measurement->timings[$phase] = (int) round((hrtime(true) - $start) / 1e6);
            if ($sqlBefore !== null) {
                $measurement->timings['counter_sql'] = (int) round(max(0, self::sqlTime() - $sqlBefore));
            }
        }
    }

    public static function cacheOutcome(string $outcome): void
    {
        if ($measurement = self::current()) {
            $measurement->cache = $outcome;
        }
    }

    public static function cacheWriteFailed(): void
    {
        if ($measurement = self::current()) {
            $measurement->writeFailed = true;
        }
    }

    public function fields(): array
    {
        return $this->cache === null ? [] : ['counter_cache' => $this->cache, 'counter_parts' => $this->timings,
            ...($this->writeFailed ? ['counter_cache_write_failed' => true] : [])];
    }

    public static function sqlTime(): float
    {
        return array_sum(array_map(fn ($connection) => $connection->totalQueryDuration(), DB::getConnections()));
    }

    private static function current(): ?self
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = request();

        return $request->routeIs('planner.book.counts', 'planner.incidents.counts')
            ? $request->attributes->get(self::ATTRIBUTE) : null;
    }
}
