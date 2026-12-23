<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierActivity;
use App\Models\DossierOperation;
use App\Models\User;
use App\Services\PlanningCounterCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class AppointmentChangeReviews
{
    public const MAX_BULK = 1000;

    private function query(): Builder
    {
        return Appointment::withTrashed()->whereHas('dossierOperation.dossier', fn ($query) => $query->whereNull('dossiers.deleted_at'));
    }

    public function counts(User $actor): array
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);
        $query = $this->query()->where('global_plus_review_pending', true);
        AppointmentChangeReviewScope::apply($query);
        $rows = $query
            ->orderBy('appointments.id')->toBase()->select(['appointments.id', 'global_plus_review_version'])->cursor();
        $pending = 0;
        $revision = 0;
        $fingerprint = hash_init('sha256');
        // Hash identities as well as versions: a simultaneous acknowledgement must not mask another edit.
        foreach ($rows as $row) {
            $pending++;
            $revision += (int) $row->global_plus_review_version;
            hash_update($fingerprint, $row->id.':'.$row->global_plus_review_version.';');
        }

        return ['pending' => $pending, 'revision' => $revision, 'fingerprint' => hash_final($fingerprint)];
    }

    public function capture(Appointment $appointment, ?User $actor): void
    {
        if (! config('crm.v2_enabled')) {
            return;
        }
        if (! $actor || ! Gate::forUser($actor)->allows('viewAny', Dossier::class)
            || ! $appointment->dossier_operation_id || in_array($appointment->external_source, ['mymar', 'mar'], true)
            || ! $appointment->isDirty(['starts_at', 'technician_id', 'ends_at', 'duration_minutes', 'status'])) {
            return;
        }
        // A status activity may have refreshed the review earlier in the same booking transaction.
        $baseline = Appointment::withTrashed()->lockForUpdate()->find($appointment->id,
            ['id', 'global_plus_review', 'global_plus_review_version', 'global_plus_review_pending']);
        if (! $baseline) {
            return;
        }
        $appointment->unsetRelation('dossierOperation');
        $before = $this->snapshot($appointment, true);
        $after = $this->snapshot($appointment, false);
        if ($before === $after) {
            return;
        }
        $reasons = [];
        if ($before['technician_id'] !== $after['technician_id']) {
            $reasons[] = 'technician';
        }
        if ($before['starts_at'] !== $after['starts_at']) {
            $reasons[] = 'schedule';
        }
        if ($reasons !== []) {
            $this->applyReview($appointment, $actor, $before, $after, $reasons, $baseline);
        } elseif ($baseline->global_plus_review_pending && AppointmentChangeReviewScope::reasons($baseline->global_plus_review ?? []) !== []
            && ! $this->sameSnapshot($baseline->global_plus_review['after'] ?? [], $after)) {
            // Refresh an existing alert, but never create one for duration or internal status changes.
            $this->applyReview($appointment, $actor, $before, $after, [], $baseline);
        }
    }

    public function captureStatusActivity(DossierActivity $activity): void
    {
        if (! config('crm.v2_enabled') || ! in_array($activity->kind, ['status_changed', 'appointment_linked', 'post_visit'], true)) {
            return;
        }
        $change = $activity->changed_fields ?? [];
        if ($activity->kind === 'appointment_linked' && ($change['link_only'] ?? false) === true) {
            return;
        }
        $previous = $change['previous_status'] ?? data_get($change, 'before.legacy_status');
        $status = $change['status'] ?? data_get($change, 'after.legacy_status');
        $actor = $activity->author;
        if (! is_int($change['operation_id'] ?? null) || (! Arr::has($change, 'previous_status') && ! Arr::has($change, 'before.legacy_status'))
            || ($previous !== null && ! is_string($previous)) || ! is_string($status)
            || ! $actor || $actor->trashed() || $actor->isExternal() || $actor->must_change_password) {
            return;
        }
        $reason = AppointmentChangeReviewScope::transition($previous, $status);
        $releasedStatus = data_get($change, 'released_appointments.0.previous_appointment_status');
        if ($reason === null && $releasedStatus === Appointment::STATUS_SCHEDULED
            && DossierStatusCatalog::describe($previous)['key'] === 'awaiting_visit') {
            $reason = 'cancelled';
        }
        // A manual/lot placement can create its native dossier and prestation in this same transaction.
        if ($reason === null && $previous === null && $activity->kind === 'appointment_linked'
            && DossierStatusCatalog::describe($status)['key'] === 'awaiting_visit') {
            $reason = 'planned';
        }
        DB::transaction(function () use ($activity, $change, $actor, $previous, $status, $reason, $releasedStatus): void {
            $operation = DossierOperation::query()->where('dossier_id', $activity->dossier_id)->lockForUpdate()->find($change['operation_id']);
            if (! $operation || $operation->legacy_status !== $status) {
                return;
            }
            $query = $operation->appointments()->withTrashed()
                ->where(fn ($query) => $query->whereNull('external_source')->orWhereNotIn('external_source', ['mymar', 'mar']));
            if (isset($change['appointment_id'])) {
                $query->whereKey($change['appointment_id']);
            }
            // A prestation can retain historical visits; only its current/latest appointment is affected.
            $appointment = $query->orderByRaw("CASE WHEN status = 'scheduled' AND deleted_at IS NULL THEN 0 ELSE 1 END")
                ->orderByDesc('starts_at')->orderByDesc('id')->lockForUpdate()->first();
            if (! $appointment || ! Gate::forUser($actor)->allows('viewAny', Dossier::class)
                || ($reason === 'planned' && ($appointment->trashed() || $appointment->status !== Appointment::STATUS_SCHEDULED))) {
                return;
            }
            $appointment->setRelation('dossierOperation', $operation);
            $snapshot = $this->snapshot($appointment, false);
            $before = [...$snapshot, 'operation_status' => $previous,
                'appointment_status' => $releasedStatus ?? $snapshot['appointment_status']];
            $after = [...$snapshot, 'operation_status' => $status];
            $pending = $appointment->global_plus_review_pending && AppointmentChangeReviewScope::reasons($appointment->global_plus_review ?? []) !== [];
            if (($reason === null && ! $pending) || ($pending && $this->sameSnapshot($appointment->global_plus_review['after'] ?? [], $after))) {
                return;
            }
            // Placement finalises the state after the scheduling observer, without adding a new trigger.
            $this->applyReview($appointment, $actor, $before, $after, $reason === null ? [] : [$reason]);
            // The status activity and its review share the transaction; do not invalidate a booking form.
            $appointment->timestamps = false;
            $appointment->saveQuietly();
            app(PlanningCounterCache::class)->invalidateIncidents();
        }, 3);
    }

    private function applyReview(Appointment $appointment, User $actor, array $before, array $after, array $reasons, ?Appointment $baseline = null): void
    {
        $baseline ??= $appointment;
        $review = $baseline->getOriginal('global_plus_review') ?? [];
        $notifiable = $reasons !== [];
        $appointment->forceFill([
            'global_plus_review_version' => (int) $baseline->getOriginal('global_plus_review_version') + (int) $notifiable,
            'global_plus_review_pending' => true,
            'global_plus_review' => ['before' => $baseline->getOriginal('global_plus_review_pending') ? ($review['before'] ?? $before) : $before,
                'reasons' => array_values(array_unique([...($baseline->getOriginal('global_plus_review_pending')
                    ? AppointmentChangeReviewScope::reasons($review) : []), ...$reasons])),
                'after' => $after, 'changed_at' => $notifiable ? now()->toIso8601String() : $review['changed_at'],
                'changed_by' => $notifiable ? $actor->id : $review['changed_by'],
                'changed_by_name' => $notifiable ? $actor->full_name : $review['changed_by_name']],
        ]);
    }

    public function search(User $actor, array $filters): LengthAwarePaginator
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);
        $query = $this->filtered($filters)->with(['dossierOperation.dossier', 'service', 'technician' => fn ($query) => $query->withTrashed(),
            'lotAppointments:id,appointment_id,lot_id', 'dossierOperation.lotAppointments:id,dossier_operation_id,lot_id']);

        return $query->orderByDesc('global_plus_review->changed_at')->orderByDesc('id')->paginate(20)->withQueryString();
    }

    private function filtered(array $filters): Builder
    {
        $query = $this->query()->where('global_plus_review_version', '>', 0);
        if (filled($filters['service_id'] ?? null)) {
            $query->where('appointments.service_id', $filters['service_id']);
        }
        if (($filters['status'] ?? 'pending') === 'excluded') {
            $query->whereNotIn('appointments.id', $this->relevantIds());
        } else {
            AppointmentChangeReviewScope::apply($query);
        }
        if (! in_array($filters['status'] ?? 'pending', ['all', 'excluded'], true)) {
            $query->where('global_plus_review_pending', ($filters['status'] ?? 'pending') === 'pending');
        }
        if (filled($filters['q'] ?? null)) {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($filters['q'])).'%';
            $query->whereHas('dossierOperation.dossier', function ($query) use ($term): void {
                $query->where(function ($query) use ($term): void {
                    foreach (['reference', 'first_name', 'last_name', 'company_name', 'legacy_lot_name'] as $column) {
                        $query->orWhereRaw("$column LIKE ? ESCAPE '!'", [$term]);
                    }
                });
            });
        }

        return $query;
    }

    public function statusCounts(User $actor, array $filters): array
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);
        $inScope = $this->filtered([...$filters, 'status' => 'all'])->toBase()
            ->selectRaw('COUNT(*) AS total, SUM(global_plus_review_pending) AS pending')->first();

        return [
            'pending' => (int) $inScope->pending,
            'done' => $inScope->total - $inScope->pending,
            'all' => (int) $inScope->total,
            'excluded' => $this->filtered([...$filters, 'status' => 'excluded'])->count(),
        ];
    }

    public function serviceOptions(User $actor, array $filters): array
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);
        $query = $this->filtered(Arr::except($filters, ['service_id']));
        $planned = (clone $query)->whereJsonContains('global_plus_review->reasons', 'planned')->whereJsonLength('global_plus_review->reasons', 1)
            ->select('appointments.service_id')->selectRaw('COUNT(*) AS total')->groupBy('appointments.service_id')->pluck('total', 'service_id');

        return (clone $query)->join('services', 'services.id', '=', 'appointments.service_id')
            ->select('services.id', 'services.name')->selectRaw('COUNT(*) AS total')->groupBy('services.id', 'services.name')->orderBy('services.name')
            ->get()->map(fn ($row) => ['id' => (int) $row->id, 'name' => $row->name, 'total' => (int) $row->total,
                'planned' => (int) ($planned[$row->id] ?? 0), 'modified' => (int) $row->total - (int) ($planned[$row->id] ?? 0)])->all();
    }

    private function relevantIds(): Builder
    {
        $query = Appointment::withTrashed()->select('id');
        AppointmentChangeReviewScope::apply($query);

        return $query;
    }

    public function bulkPreview(User $actor, array $filters): ?array
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);
        if (($filters['status'] ?? 'pending') !== 'pending') {
            return null;
        }
        $rows = $this->filtered($filters)->with(['dossierOperation', 'technician' => fn ($query) => $query->withTrashed()])
            ->orderBy('id')->limit(self::MAX_BULK + 1)->get(['id', 'dossier_operation_id', 'technician_id', 'starts_at', 'ends_at',
                'duration_minutes', 'status', 'deleted_at', 'global_plus_review_version']);
        if ($rows->isEmpty()) {
            return null;
        }
        if ($rows->count() > self::MAX_BULK) {
            return ['count' => $rows->count(), 'snapshot' => null];
        }

        return ['count' => $rows->count(), 'snapshot' => Crypt::encryptString(json_encode([
            'purpose' => 'global-plus-bulk-v2', 'actor' => $actor->id, 'issued' => now()->timestamp,
            'rows' => $rows->map(fn ($row) => ['id' => $row->id, 'version' => $row->global_plus_review_version,
                'state' => $this->stateFingerprint($row)])->all(),
        ], JSON_THROW_ON_ERROR))];
    }

    public function acknowledgeBulk(User $actor, string $snapshot): int
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);
        try {
            $data = json_decode(Crypt::decryptString($snapshot), true, 8, JSON_THROW_ON_ERROR);
            $valid = ($data['purpose'] ?? null) === 'global-plus-bulk-v2' && ($data['actor'] ?? null) === $actor->id
                && is_int($data['issued'] ?? null) && $data['issued'] <= now()->timestamp
                && $data['issued'] >= now()->subMinutes(15)->timestamp && is_array($data['rows'] ?? null)
                && array_is_list($data['rows']) && count($data['rows']) >= 1 && count($data['rows']) <= self::MAX_BULK;
            if (! $valid) {
                throw new \RuntimeException('Invalid selection.');
            }
            foreach ($data['rows'] ?? [] as $row) {
                $valid = $valid && is_array($row) && is_int($row['id'] ?? null) && $row['id'] > 0
                    && is_int($row['version'] ?? null) && $row['version'] > 0
                    && is_string($row['state'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $row['state']) === 1;
            }
            if (! $valid || count(array_unique(array_column($data['rows'], 'id'))) !== count($data['rows'])) {
                throw new \RuntimeException('Invalid selection.');
            }
        } catch (\Throwable) {
            throw ValidationException::withMessages(['snapshot' => 'Cette sélection est expirée ou invalide. Rechargez la file avant de confirmer.']);
        }

        return DB::transaction(function () use ($actor, $data): int {
            $ids = array_column($data['rows'], 'id');
            $links = $this->query()->whereIn('appointments.id', $ids)->join('dossier_operations', 'dossier_operations.id', '=', 'appointments.dossier_operation_id')
                ->toBase()->get(['dossier_operations.id', 'dossier_operations.dossier_id']);
            $dossiers = Dossier::query()->whereIn('id', $links->pluck('dossier_id')->unique())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            // Locking reads avoid stale relation snapshots under MySQL REPEATABLE READ.
            $operations = DossierOperation::query()->whereIn('id', $links->pluck('id')->unique())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $appointments = $this->query()->with(['technician' => fn ($query) => $query->withTrashed()])
                ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $count = 0;
            foreach ($data['rows'] as $row) {
                $appointment = $appointments->get($row['id']);
                if (! $appointment || AppointmentChangeReviewScope::reasons($appointment->global_plus_review ?? []) === []) {
                    throw ValidationException::withMessages(['snapshot' => 'La sélection a changé. Aucun lot partiel : rechargez la file.']);
                }
                $operation = $operations->get($appointment->dossier_operation_id);
                $dossier = $operation ? $dossiers->get($operation->dossier_id) : null;
                abort_unless($operation && $dossier, 404);
                $appointment->setRelation('dossierOperation', $operation);
                $count += (int) $this->acknowledgeLocked($actor, $appointment, $dossier, $row['version'], $row['state']);
            }

            return $count;
        }, 3);
    }

    public function acknowledge(User $actor, int $id, int $version, string $state): void
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);
        $link = $this->query()->where('appointments.id', $id)->join('dossier_operations', 'dossier_operations.id', '=', 'appointments.dossier_operation_id')
            ->toBase()->first(['dossier_operations.id', 'dossier_operations.dossier_id']);
        abort_unless($link, 404);
        DB::transaction(function () use ($actor, $id, $version, $state, $link): void {
            $dossier = Dossier::query()->lockForUpdate()->findOrFail($link->dossier_id);
            $operation = DossierOperation::query()->where('dossier_id', $dossier->id)->lockForUpdate()->findOrFail($link->id);
            $appointment = Appointment::withTrashed()->with(['technician' => fn ($query) => $query->withTrashed()])->lockForUpdate()->findOrFail($id);
            abort_unless($appointment->dossier_operation_id === $operation->id && $appointment->global_plus_review_version > 0, 404);
            $appointment->setRelation('dossierOperation', $operation);
            $this->acknowledgeLocked($actor, $appointment, $dossier, $version, $state);
        }, 3);
    }

    private function acknowledgeLocked(User $actor, Appointment $appointment, Dossier $dossier, int $version, string $state): bool
    {
        Gate::forUser($actor)->authorize('update', $dossier);
        abort_unless(AppointmentChangeReviewScope::reasons($appointment->global_plus_review ?? []) !== [], 422, 'Modification hors du périmètre Global+.');
        if ($appointment->global_plus_review_version !== $version || ! hash_equals($this->stateFingerprint($appointment), $state)) {
            throw ValidationException::withMessages(['version' => 'Ce RDV a encore changé. Rechargez la file et reportez la dernière version avant de valider.']);
        }
        if (! $appointment->global_plus_review_pending) {
            return false;
        }
        // A manual acknowledgement does not change the visit or invalidate a scheduling form.
        $review = $this->presentation($appointment)['review'];
        $appointment->timestamps = false;
        $appointment->forceFill(['global_plus_review_pending' => false, 'global_plus_review' => [
            ...$review, 'acknowledged_at' => now()->toIso8601String(),
            'acknowledged_by' => $actor->id, 'acknowledged_by_name' => $actor->full_name,
        ]])->save();
        $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'global_plus_change_acknowledged',
            'body' => 'Modification du RDV #'.$appointment->id.' marquée comme reportée manuellement sur Global+ (version '.$version.').',
            'client_visible' => false, 'delegataire_visible' => false,
            'changed_fields' => ['appointment_id' => $appointment->id, 'review_version' => $version, 'review' => $appointment->global_plus_review]]);

        return true;
    }

    private function snapshot(Appointment $appointment, bool $original): array
    {
        $technicianId = (int) ($original ? $appointment->getOriginal('technician_id') : $appointment->technician_id);
        $technician = $appointment->relationLoaded('technician') && ($appointment->technician?->id === $technicianId
            || ($appointment->technician === null && (int) $appointment->technician_id === $technicianId && ! $appointment->isDirty('technician_id')))
            ? $appointment->technician : User::withTrashed()->find($technicianId);

        return ['technician_id' => $technicianId, 'technician' => $technician?->full_name ?: 'Technicien indisponible',
            'starts_at' => AppointmentDateTime::formatStored($original ? $appointment->getOriginal('starts_at') : $appointment->starts_at),
            'ends_at' => AppointmentDateTime::formatStored($original ? $appointment->getOriginal('ends_at') : $appointment->ends_at),
            'duration_minutes' => (int) ($original ? $appointment->getOriginal('duration_minutes') : $appointment->duration_minutes),
            'appointment_status' => $original ? $appointment->getOriginal('status') : $appointment->status,
            'operation_status' => $appointment->dossierOperation?->legacy_status];
    }

    public function presentation(Appointment $appointment): array
    {
        $review = $appointment->global_plus_review ?? [];
        if ($appointment->global_plus_review_pending && AppointmentChangeReviewScope::reasons($review) !== []) {
            // Existing stale snapshots are corrected for display only; the original history remains untouched.
            $current = $this->snapshot($appointment, false);
            if (! $this->sameSnapshot($review['after'] ?? [], $current)) {
                $review['reasons'] = AppointmentChangeReviewScope::reasons($review);
                $review['recorded_after'] ??= $review['after'] ?? [];
                $review['after'] = $current;
            }
        }

        return ['review' => $review, 'state' => $this->stateFingerprint($appointment)];
    }

    private function sameSnapshot(array $before, array $after): bool
    {
        return Arr::sortRecursive($before) === Arr::sortRecursive($after);
    }

    public function stateFingerprint(Appointment $appointment): string
    {
        return hash('sha256', json_encode([$appointment->id, $appointment->dossier_operation_id,
            $appointment->trashed(), $this->snapshot($appointment, false)], JSON_THROW_ON_ERROR));
    }

    public static function appointmentStatusLabel(?string $status): string
    {
        return match ($status) {
            Appointment::STATUS_SCHEDULED => 'Planifié', Appointment::STATUS_PROBLEM => 'Problème RDV',
            Appointment::STATUS_CANCELLED => 'RDV annulé', default => $status ?: 'Non renseigné',
        };
    }

    public static function operationStatusLabel(?string $status): string
    {
        $description = DossierStatusCatalog::describe($status);

        return $description['key'] === 'unknown' ? ($status ?: 'Non renseigné') : $description['label'];
    }
}
