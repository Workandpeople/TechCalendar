<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class PlanningCounterCache
{
    private const PREFIX = 'planning:indicators:v1:';

    private array $pending = [];

    public static function bookingScope(): string
    {
        return config('crm.v2_enabled') ? 'booking:v2' : 'booking:legacy';
    }

    public function invalidateIncidents(): void
    {
        $this->invalidate('incidents:planning');
        $this->invalidate('incidents:billing');
    }

    public function invalidate(string $scope): void
    {
        // A lot import can touch thousands of rows in a single transaction.
        if (isset($this->pending[$scope])) {
            return;
        }
        $this->pending[$scope] = true;
        DB::afterRollBack(function () use ($scope): void {
            unset($this->pending[$scope]);
        });
        DB::afterCommit(function () use ($scope): void {
            unset($this->pending[$scope]);
            self::forget($scope);
        });
    }

    private static function forget(string $scope): void
    {
        try {
            $cache = Cache::store(config('crm.planning_counter_cache_store', 'file'));
            $cache->put(self::PREFIX.$scope.':revision', bin2hex(random_bytes(12)), 120);
            $cache->forget(self::PREFIX.$scope);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public static function snapshot(string $scope, Closure $compute, bool $refresh): array
    {
        $key = self::PREFIX.$scope;
        $cache = Cache::store(config('crm.planning_counter_cache_store', 'file'));

        $outcome = $refresh ? 'forced' : 'miss';
        try {
            if (! $refresh && is_array($cached = PlanningCounterPerformance::track('cache_read', fn () => $cache->get($key)))) {
                PlanningCounterPerformance::cacheOutcome('hit');

                return $cached;
            }
            $revision = $cache->get($key.':revision');
        } catch (Throwable $exception) {
            PlanningCounterPerformance::cacheOutcome('error');
            report($exception);

            return $compute();
        }

        PlanningCounterPerformance::cacheOutcome($outcome);
        $counts = $compute();
        try {
            // A poll started before a write must not repopulate the invalidated cache.
            if ($revision !== $cache->get($key.':revision')) {
                return $counts;
            }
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
