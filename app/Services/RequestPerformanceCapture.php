<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

class RequestPerformanceCapture
{
    public const MINUTES = 10;

    public const MAX_BYTES = 524288;

    private const MAX_RECORD_BYTES = 512;

    private const KEY = 'crm:request-performance:active';

    public function activeId(): ?string
    {
        return Cache::store('file')->get(self::KEY);
    }

    public function start(): bool
    {
        return $this->withFile('c+b', LOCK_EX, function ($file): bool {
            if ($this->activeId() !== null) {
                return false;
            }

            $run = [
                'id' => (string) Str::uuid(),
                'started_at' => now()->timestamp,
                'expires_at' => now()->addMinutes(self::MINUTES)->timestamp,
            ];
            $header = json_encode($run, JSON_THROW_ON_ERROR)."\n";
            if (! ftruncate($file, 0) || fwrite($file, $header) !== strlen($header) || ! fflush($file)
                || ! Cache::store('file')->put(self::KEY, $run['id'], now()->addMinutes(self::MINUTES))) {
                throw new RuntimeException('Unable to start the CRM performance capture.');
            }

            return true;
        }) ?? throw new RuntimeException('Unable to open the CRM performance capture.');
    }

    public function stop(): void
    {
        $this->withFile('r+b', LOCK_EX, fn () => Cache::store('file')->forget(self::KEY));
    }

    public function record(string $id, array $sample): void
    {
        $line = json_encode($sample, JSON_THROW_ON_ERROR)."\n";
        if (strlen($line) > self::MAX_RECORD_BYTES) {
            return;
        }

        $this->withFile('r+b', LOCK_EX | LOCK_NB, function ($file) use ($id, $line): void {
            if (fstat($file)['size'] >= self::MAX_BYTES - self::MAX_RECORD_BYTES || $this->activeId() !== $id) {
                return;
            }

            fseek($file, 0, SEEK_END);
            fwrite($file, $line);
        });
    }

    public function report(): ?array
    {
        $snapshot = $this->withFile('rb', LOCK_SH, function ($file): ?array {
            $header = fgets($file, self::MAX_RECORD_BYTES);
            $run = $header === false ? null : json_decode($header, true);
            if (! isset($run['id'], $run['started_at'], $run['expires_at'])) {
                return null;
            }

            return [
                ...$run,
                'active' => $this->activeId() === $run['id'],
                'full' => fstat($file)['size'] >= self::MAX_BYTES - self::MAX_RECORD_BYTES,
                'samples' => stream_get_contents($file, self::MAX_BYTES),
            ];
        });
        if ($snapshot === null) {
            return null;
        }

        $groups = [];
        $counterGroups = [];
        foreach (explode("\n", $snapshot['samples'] ?: '') as $line) {
            $sample = json_decode($line, true);
            if (is_array($sample)) {
                $groups[$sample['method'].' '.$sample['route'].' '.$sample['type']][] = $sample;
                $cache = $sample['counter_cache'] ?? null;
                if ($sample['status'] === 200 && is_string($cache) && isset(PlanningCounterPerformance::LABELS[$cache])
                    && isset($sample['counter_parts']['counter'], $sample['counter_parts']['counter_sql'])) {
                    $counterGroups[$sample['route'].' '.$cache][] = $sample;
                }
            }
        }
        unset($snapshot['samples'], $snapshot['id']);
        $routes = array_map(fn (array $samples) => $this->summarize($samples), array_values($groups));
        usort($routes, fn (array $left, array $right) => $right['p95_ms'] <=> $left['p95_ms'] ?: $right['max_ms'] <=> $left['max_ms']);

        ksort($counterGroups);

        return [...$snapshot, 'routes' => $routes, 'total' => array_sum(array_column($routes, 'count')),
            'planning_counters' => array_map($this->summarizeCounter(...), array_values($counterGroups))];
    }

    private function summarizeCounter(array $samples): array
    {
        $timings = [];
        $outside = [];
        $outsideSql = [];
        foreach ($samples as $sample) {
            foreach ($sample['counter_parts'] as $phase => $duration) {
                $timings[$phase][] = $duration;
            }
            $outside[] = max(0, $sample['prepare_ms'] - $sample['counter_parts']['counter']);
            $outsideSql[] = max(0, $sample['sql_ms'] - $sample['counter_parts']['counter_sql']);
        }
        $average = static fn (array $values): int => (int) round(array_sum($values) / count($values));

        return [
            ...$this->summarize($samples),
            'cache' => $samples[0]['counter_cache'],
            'avg_phases' => array_map($average, $timings),
            'avg_outside_ms' => $average($outside),
            'avg_outside_sql_ms' => $average($outsideSql),
            'write_failures' => count(array_filter($samples, fn (array $sample) => $sample['counter_cache_write_failed'] ?? false)),
        ];
    }

    private function summarize(array $samples): array
    {
        $count = count($samples);
        $times = array_column($samples, 'total_ms');
        sort($times, SORT_NUMERIC);
        $statuses = array_count_values(array_column($samples, 'status'));
        ksort($statuses, SORT_NUMERIC);

        return [
            ...array_intersect_key($samples[0], array_flip(['route', 'method', 'type'])),
            'count' => $count,
            'statuses' => $statuses,
            'avg_ms' => (int) round(array_sum($times) / $count),
            'p95_ms' => $times[(int) ceil(0.95 * $count) - 1],
            'max_ms' => $times[$count - 1],
            'avg_prepare_ms' => (int) round(array_sum(array_column($samples, 'prepare_ms')) / $count),
            'avg_sql_ms' => (int) round(array_sum(array_column($samples, 'sql_ms')) / $count),
        ];
    }

    private function withFile(string $mode, int $lock, Closure $callback): mixed
    {
        $file = @fopen(config('app.performance_capture_path', storage_path('framework/cache/crm-performance.jsonl')), $mode);
        if ($file === false) {
            return null;
        }

        try {
            return flock($file, $lock) ? $callback($file) : null;
        } finally {
            fclose($file);
        }
    }
}
