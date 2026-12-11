<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class PlanningCounterCache
{
    public static function snapshot(string $scope, Closure $compute, bool $refresh): array
    {
        $key = 'planning:indicators:v1:'.$scope;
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
