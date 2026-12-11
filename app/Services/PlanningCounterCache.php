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

        if (! $refresh) {
            try {
                if (is_array($cached = $cache->get($key))) {
                    return $cached;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $counts = $compute();
        try {
            $cache->put($key, $counts, 15);
        } catch (Throwable $exception) {
            report($exception);
        }

        return $counts;
    }
}
