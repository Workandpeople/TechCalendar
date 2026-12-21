<?php

namespace App\Services\Crm;

use App\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class TrackingSearchPage
{
    /** One grouped count replaces the pagination count. MAR rows are already in the local snapshot. */
    public function filteredPage(Builder $nativeQuery, array $mar, array $filters): array
    {
        $now = CarbonImmutable::now('Europe/Paris');
        $source = $filters['source'] ?? 'all';
        $period = $filters['period'] ?? 'all';
        $service = (int) ($filters['service_id'] ?? 0);
        $counts = ['service_id' => [], 'period' => ['past' => 0, 'upcoming' => 0, 'ongoing' => 0], 'source' => []];
        $nativeTotal = 0;
        if ($source === 'mar') {
            $nativeQuery->whereRaw('1=0');
        } else {
            $groups = (clone $nativeQuery)->toBase()->reorder()->select('service_id')
                ->selectRaw("CASE WHEN starts_at > ? THEN 'upcoming' WHEN ends_at > ? THEN 'ongoing' ELSE 'past' END AS slot, COUNT(*) AS amount", [$now, $now])
                ->groupBy('service_id', 'slot')->get();
            foreach ($groups as $row) {
                if (! $service || (int) $row->service_id === $service) {
                    $counts['period'][$row->slot] += $row->amount;
                }
                if ($period === 'all' || $period === $row->slot) {
                    $id = (int) $row->service_id;
                    $counts['service_id'][$id] = ($counts['service_id'][$id] ?? 0) + $row->amount;
                    if (! $service || $id === $service) {
                        $nativeTotal += $row->amount;
                    }
                }
            }
            $counts['source']['cofrac'] = $nativeTotal;
            AppointmentTimeline::apply($nativeQuery, $period, $now);
            if ($service) {
                $nativeQuery->where('service_id', $service);
            }
        }

        $acceptsMar = $service && $mar['events'] && Service::whereKey($service)->where('type', Service::TYPE_MAR)->exists();
        $events = [];
        $counts['mar_after_works'] = 0;
        foreach ($mar['events'] as $event) {
            $slot = CarbonImmutable::parse($event['start']) > $now ? 'upcoming'
                : (CarbonImmutable::parse($event['end']) > $now ? 'ongoing' : 'past');
            $afterWorks = $event['extendedProps']['visit_phase'] === 'after_works';
            $matchesPeriod = $period === 'all' || $slot === $period;
            if ($matchesPeriod && $afterWorks) {
                $counts['mar_after_works']++;
            }
            if (! $service || ($acceptsMar && $afterWorks)) {
                $counts['period'][$slot]++;
                if ($matchesPeriod) {
                    $events[] = $event;
                }
            }
        }
        if (in_array($mar['state'], ['observing', 'disabled'], true)) {
            $counts['source']['mar'] = count($events);
            if ($source === 'all') {
                $counts['source']['all'] = $nativeTotal + count($events);
            }
        } elseif ($source !== 'cofrac') {
            unset($counts['period'], $counts['service_id']);
        }

        return ['filter_counts' => $counts] + $this->paginate($nativeQuery, $events, (int) ($filters['page'] ?? 1),
            (int) ($filters['limit'] ?? 50), $filters['sort'] ?? 'starts_desc', $nativeTotal);
    }

    public function paginate(Builder $nativeQuery, array $marEvents, int $page, int $limit, string $sort = 'starts_desc', ?int $nativeTotal = null): array
    {
        $direction = str_ends_with($sort, '_asc') ? 1 : -1;
        $column = str_starts_with($sort, 'duration_') ? 'duration_minutes' : 'starts_at';
        $order = $direction === 1 ? 'asc' : 'desc';
        $total = ($nativeTotal ?? (clone $nativeQuery)->count()) + count($marEvents);
        $offset = ($page - 1) * $limit;
        // At most all cached MAR rows can precede this page. Never load the full native history.
        $nativeOffset = max(0, $offset - count($marEvents));
        $nativeRows = (clone $nativeQuery)->withoutEagerLoads()->select(['appointments.id', 'appointments.starts_at', 'appointments.duration_minutes'])
            ->reorder()->orderBy($column, $order)->orderBy('starts_at', $order)->orderByDesc('id')->offset($nativeOffset)->limit($limit + count($marEvents))->get();
        $rows = $nativeRows->map(fn ($row) => ['id' => $row->id, 'time' => $row->starts_at?->getTimestamp() ?? PHP_INT_MIN,
            'sort' => $column === 'duration_minutes' ? $row->duration_minutes : $row->starts_at?->getTimestamp() ?? PHP_INT_MIN, 'native' => 1])->all();
        foreach ($marEvents as $event) {
            $time = CarbonImmutable::parse($event['start'])->getTimestamp();
            $rows[] = ['id' => $event['extendedProps']['source_rdv_id'], 'time' => $time,
                'sort' => $column === 'duration_minutes' ? ($event['extendedProps']['duration_minutes'] ?? 0) : $time, 'native' => 0, 'event' => $event];
        }
        usort($rows, fn ($a, $b) => $direction * ([$a['sort'], $a['time']] <=> [$b['sort'], $b['time']])
            ?: [$b['native'], $b['id']] <=> [$a['native'], $a['id']]);
        $rows = array_slice($rows, $offset - $nativeOffset, $limit);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'limit' => $limit, 'last_page' => max(1, (int) ceil($total / $limit))];
    }
}
