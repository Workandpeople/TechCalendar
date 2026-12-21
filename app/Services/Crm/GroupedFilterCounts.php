<?php

namespace App\Services\Crm;

use Illuminate\Database\Eloquent\Builder;

final class GroupedFilterCounts
{
    /** Use the caller's authorized scope before applying the dropdown filters. */
    public static function users(Builder $scope, array $filters): array
    {
        $columns = ['role' => 'role', 'admin' => 'admin', 'status' => 'deleted_at IS NULL'];

        return self::count($scope, $columns, $filters, ['status' => ['trashed', 'active']]);
    }

    public static function active(Builder $scope, array $filters, bool $byKind = false): array
    {
        $columns = $byKind ? ['kind' => 'kind', 'status' => 'is_active'] : ['status' => 'is_active'];

        return self::count($scope, $columns, $filters, ['status' => ['inactive', 'active']]);
    }

    public static function incidents(Builder $scope, array $filters, bool $billing): array
    {
        $columns = ['source' => 'source', 'status' => 'planning_status', 'reason' => 'reason'];
        if ($billing) {
            $columns['billing'] = 'billing_status';
        }

        return self::count($scope, $columns, $filters);
    }

    /** A dossier may match multiple options of a facet (e.g. SAV and Corse). */
    public static function accumulate(array &$counts, array $options, array $filters, int $amount = 1): void
    {
        $missed = [];
        foreach ($options as $key => $values) {
            if (filled($filters[$key] ?? null) && $filters[$key] !== 'all' && ! in_array((string) $filters[$key], $values, true)) {
                $missed[] = $key;
            }
        }
        foreach ($options as $key => $values) {
            if (! $missed || $missed === [$key]) {
                foreach ($values as $value) {
                    $counts[$key][$value] = ($counts[$key][$value] ?? 0) + $amount;
                }
            }
        }
    }

    /** One grouped query per list; a filter never hides its own alternatives. */
    private static function count(Builder $scope, array $columns, array $filters, array $labels = []): array
    {
        $groups = (clone $scope)->reorder()->toBase()->selectRaw('COUNT(*) AS amount');
        foreach ($columns as $key => $expression) {
            $groups->selectRaw($expression.' AS facet_'.$key)->groupBy('facet_'.$key);
        }

        $counts = [];
        foreach ($groups->get() as $row) {
            $values = [];
            foreach ($columns as $key => $_) {
                $value = $row->{'facet_'.$key};
                $values[$key] = [$labels[$key][$value] ?? (string) $value];
            }
            self::accumulate($counts, $values, $filters, $row->amount);
        }

        return $counts;
    }
}
