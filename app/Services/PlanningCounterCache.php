<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class PlanningCounterCache
{
    private const PREFIX = 'planning:indicators:v1:';

    public static function forget(string $scope): void
    {
        try {
            Cache::store(config('crm.planning_counter_cache_store', 'file'))->forget(self::PREFIX.$scope);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public static function snapshot(string $scope, Closure $compute, bool $refresh): array
    {
        $key = self::PREFIX.$scope;
        $cache = Cache::store(config('crm.planning_counter_cache_store', 'file'));

        $outcome = $refresh ? 'forced' : 'miss';
        if (! $refresh) {
            try {
                if (is_array($cached = PlanningCounterPerformance::track('cache_read', fn () => $cache->get($key)))) {
                    PlanningCounterPerformance::cacheOutcome('hit');

                    return $cached;
                }
            } catch (Throwable $exception) {
                $outcome = 'error';
                report($exception);
            }
        }

        PlanningCounterPerformance::cacheOutcome($outcome);
        $counts = $compute();
        try {
            if (! PlanningCounterPerformance::track('cache_write', fn () => $cache->put($key, $counts, 15))) {
                PlanningCounterPerformance::cacheWriteFailed();
            }
        } catch (Throwable $exception) {
            PlanningCounterPerformance::cacheWriteFailed();
            report($exception);
        }

        return $counts;
    }
}
