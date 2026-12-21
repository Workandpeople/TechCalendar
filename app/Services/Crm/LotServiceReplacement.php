<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierActivity;
use App\Models\DossierDocument;
use App\Models\DossierOperation;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\LotServiceVariants;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

final class LotServiceReplacement
{
    /** Use the full lot, never the filtered page currently displayed. */
    public static function sources(Lot $lot, Collection $rows): array
    {
        return $rows->countBy(fn ($row) => (int) ($row->service_id ?? $lot->service_id))
            ->map(fn ($count, $id) => ['id' => (int) $id, 'count' => $count])->values()->all();
    }

    public function preview(User $actor, Lot $lot, int $source, int $target): array
    {
        LotClientAssignment::authorize($actor);
        $plan = $this->plan($actor, $lot, $source, $target, false);

        return $plan['summary'] + [
            'confirmation' => $plan['summary']['changed']
                ? Crypt::encryptString(now()->addMinutes(10)->timestamp.':'.$plan['fingerprint'])
                : null,
        ];
    }

    /** Called with the lot locked, in the same transaction as the rest of the form. */
    public function apply(User $actor, Lot $lot, int $source, int $target, ?string $confirmation): array
    {
        try {
            [$expires, $proof] = explode(':', Crypt::decryptString($confirmation ?? ''), 2) + [1 => ''];
        } catch (DecryptException) {
            throw ValidationException::withMessages(['service_id' => 'Vérifiez et confirmez le remplacement des fiches avant d’enregistrer.']);
        }
        $plan = $this->plan($actor, $lot, $source, $target, true);
        if ((int) $expires < now()->timestamp || ! hash_equals($plan['fingerprint'], $proof) || ! $plan['summary']['changed']) {
            throw ValidationException::withMessages(['service_id' => 'L’aperçu a expiré ou le lot a changé. Vérifiez à nouveau les fiches à remplacer.']);
        }

        $changes = collect($plan['updates']);
        if ($plan['default'] !== $lot->service_id && $lot->service_id) {
            // Keep protected rows that used to inherit the lot default on their original sheet.
            $lot->appointments()->whereNull('service_id')->whereNotIn('id', $changes->keys())
                ->update(['service_id' => $lot->service_id]);
        }
        foreach ($changes->groupBy('service_id', preserveKeys: true) as $serviceId => $group) {
            $service = $group->first();
            $lot->appointments()->whereKey($group->keys()->all())->update([
                'service_id' => $serviceId, 'service_name' => $service['name'], 'service_type' => $service['type'],
                'duration_minutes' => $service['duration'],
            ]);
            $operations = $group->pluck('operation_id')->filter();
            if ($operations->isNotEmpty()) {
                DossierOperation::whereKey($operations->all())->update(['service_id' => $serviceId]);
            }
            $appointments = $group->flatMap(fn ($change) => array_keys($change['visits']));
            if ($appointments->isNotEmpty()) {
                Appointment::whereKey($appointments->all())->where('status', Appointment::STATUS_SCHEDULED)
                    ->update(['service_id' => $serviceId]);
            }
        }
        $linked = $changes->whereNotNull('dossier_id');
        if ($linked->isNotEmpty()) {
            Dossier::whereKey($linked->pluck('dossier_id')->unique()->all())->increment('version');
            $now = now();
            foreach ($linked->chunk(250) as $chunk) {
                DossierActivity::insert($chunk->map(fn ($change, $id) => [
                    'author_id' => $actor->id, 'dossier_id' => $change['dossier_id'], 'kind' => 'service_changed',
                    'body' => 'Fiche remplacée depuis le lot '.$lot->name.' : '.$change['name'].'.',
                    'changed_fields' => json_encode([
                        'lot_id' => $lot->id, 'lot_appointment_id' => $id, 'operation_id' => $change['operation_id'],
                        'previous_service_id' => $source, 'service_id' => $change['service_id'],
                        'engagement_date' => $change['date'], 'appointment_ids' => array_keys($change['visits']),
                    ], JSON_THROW_ON_ERROR),
                    'client_visible' => false, 'delegataire_visible' => false, 'created_at' => $now, 'updated_at' => $now,
                ])->values()->all());
            }
        }

        return ['service_id' => $plan['default'], 'rows' => $changes->keys()->all(), 'summary' => $plan['summary']];
    }

    private function plan(User $actor, Lot $lot, int $source, int $target, bool $lock): array
    {
        if (Lot::isArchivedStatus($lot->status)) {
            throw ValidationException::withMessages(['service_id' => 'Les fiches d’un lot archivé ne peuvent pas être remplacées.']);
        }
        $selected = Service::query()->catalog()->when($lock, fn ($q) => $q->sharedLock())->find($target);
        if (! $selected) {
            throw ValidationException::withMessages(['service_id' => 'Choisissez une prestation active.']);
        }
        $all = $lot->appointments()->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get([
            'id', 'service_id', 'source', 'dossier_operation_id', 'appointment_id', 'engagement_date',
            'physical_satisfaction', 'contact_satisfaction', 'contact_processed_at', 'status', 'added_to_global_plus',
            'global_plus_demand_id', 'global_plus_intervention_id', 'global_plus_status', 'global_plus_created_at',
        ]);
        $rows = $all->filter(fn ($row) => (int) ($row->service_id ?? $lot->service_id) === $source);
        if ($rows->isEmpty() && ($all->isNotEmpty() || (int) $lot->service_id !== $source)) {
            throw ValidationException::withMessages(['source_service_id' => 'La fiche à remplacer ne correspond pas à ce lot.']);
        }

        $variants = new LotServiceVariants($selected, $lock);
        $links = $this->links($rows, $source, $lock);
        $updates = $skipped = $totals = [];
        $withoutDate = $scheduled = 0;
        foreach ($rows as $row) {
            [$operation, $visits, $reason] = $links[$row->id];
            $matches = $variants->matches($row->engagement_date);
            if (! $reason && $matches->count() !== 1) {
                $reason = $matches->isEmpty() ? 'Aucune variante valide à la date du devis' : 'Plusieurs variantes valides à la date du devis';
            }
            $service = $matches->first();
            if (! $reason && $service->id === $source) {
                $reason = 'Fiche déjà correcte';
            }
            if (! $reason && $visits->contains(fn ($visit) => ! $visit->technician?->services->contains('id', $service->id))) {
                $reason = 'Technicien non habilité pour la variante';
            }
            if ($reason) {
                $skipped[$row->id] = $reason;
                continue;
            }

            $updates[$row->id] = [
                'service_id' => $service->id, 'name' => $service->name, 'type' => $service->type,
                'duration' => $service->average_duration_minutes, 'date' => $row->engagement_date,
                'operation_id' => $operation?->id, 'dossier_id' => $operation?->dossier_id,
                'version' => $operation?->dossier?->version,
                'visits' => $visits->mapWithKeys(fn ($visit) => [$visit->id => $visit->only(['technician_id', 'starts_at', 'ends_at'])])->all(),
            ];
            $totals[$service->id] ??= ['name' => $service->name, 'count' => 0];
            $totals[$service->id]['count']++;
            $withoutDate += (int) ! $row->engagement_date;
            $scheduled += $visits->count();
        }
        $default = $source === (int) $lot->service_id || $rows->count() === $all->count() ? $target : $lot->service_id;
        $summary = [
            'changed' => count($updates), 'unchanged' => $all->count() - count($updates),
            'other' => $all->count() - $rows->count(), 'excluded' => array_count_values($skipped),
            'variants' => array_values($totals), 'without_date' => $withoutDate, 'scheduled' => $scheduled,
        ];
        $fingerprint = hash('sha256', json_encode([
            $actor->id, $lot->id, $lot->service_id, $source, $target, $default, $updates, $skipped, $summary,
        ], JSON_THROW_ON_ERROR));

        return compact('summary', 'updates', 'default', 'fingerprint');
    }

    /** Collect all three link formats in batches. Ambiguous links must not affect another lot. */
    private function links(Collection $rows, int $source, bool $lock): array
    {
        $byVisit = Appointment::withTrashed()->whereKey($rows->pluck('appointment_id')->filter()->all())
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['id', 'dossier_operation_id', 'status', 'deleted_at'])->keyBy('id');
        $ids = $rows->pluck('dossier_operation_id')->concat($byVisit->pluck('dossier_operation_id'))->filter()->unique();
        $operations = DossierOperation::query()->where(function ($query) use ($ids, $rows) {
            $query->whereIn('id', $ids)->orWhere(fn ($owned) => $owned->where('source', 'lot')
                ->whereIn('source_reference', $rows->pluck('id')->map(fn ($id) => (string) $id)));
        })->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())
            ->select(['id', 'dossier_id', 'source', 'source_reference', 'service_id', 'legacy_status',
                'control_submitted_at', 'control_validated_at', 'report_document_id', 'inspected_on',
                'control_outcome', 'visit_appointment_id'])
            ->selectRaw('global_plus_export IS NOT NULL AS has_global_export')
            ->withExists('capceeReports')
            ->with(['dossier' => fn ($q) => $q->select('id', 'version', 'billing_review_required', 'deleted_at')
                ->withExists('billings')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())])
            ->get()->keyBy('id');
        $bySource = $operations->where('source', 'lot')->keyBy('source_reference');
        $visits = Appointment::query()->where('status', Appointment::STATUS_SCHEDULED)
            ->where(fn ($q) => $q->whereIn('dossier_operation_id', $operations->keys())->orWhereIn('id', $byVisit->keys()))
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())
            ->with(['technician' => fn ($q) => $q->internal()->where('role', 2)->where('admin', false)
                ->select('id')->when($lock, fn ($q) => $q->sharedLock()),
                'technician.services' => fn ($q) => $q->select('services.id')->when($lock, fn ($q) => $q->sharedLock())])
            ->get(['id', 'dossier_operation_id', 'service_id', 'technician_id', 'starts_at', 'ends_at', 'external_source', 'global_plus_review_pending'])
            ->keyBy('id');
        $byOperation = $visits->whereNotNull('dossier_operation_id')->groupBy('dossier_operation_id');
        $otherLinks = LotAppointment::query()->where(fn ($q) => $q->whereIn('dossier_operation_id', $operations->keys())
            ->orWhereIn('appointment_id', $visits->keys()))->get(['id', 'dossier_operation_id', 'appointment_id']);
        $operationRows = $otherLinks->whereNotNull('dossier_operation_id')->groupBy('dossier_operation_id');
        $visitRows = $otherLinks->whereNotNull('appointment_id')->groupBy('appointment_id');
        $reported = DossierDocument::query()->whereIn('dossier_operation_id', $operations->keys())
            ->where('document_type', 'report')->pluck('dossier_operation_id')->flip();

        $links = [];
        foreach ($rows as $row) {
            $appointment = $byVisit->get($row->appointment_id);
            $references = array_unique(array_filter([$row->dossier_operation_id, $appointment?->dossier_operation_id, $bySource->get($row->id)?->id]));
            $operation = $operations->get(reset($references));
            $scheduled = $byOperation->get($operation?->id, collect());
            if ($visits->has($row->appointment_id)) {
                $scheduled = $scheduled->merge([$visits->get($row->appointment_id)])->unique('id');
            }
            $ambiguous = count($references) > 1 || ($references && ! $operation)
                || ($row->appointment_id && ! $appointment) || ($row->source === LotAppointment::SOURCE_CRM_LINK && ! $operation)
                || ($operation && ($operation->service_id !== $source
                    || ($operation->source === 'lot' && (int) $operation->source_reference !== $row->id)
                    || $operationRows->get($operation->id, collect())->contains(fn ($link) => $link->id !== $row->id)))
                || $scheduled->contains(fn ($visit) => $visit->service_id !== $source
                    || $visitRows->get($visit->id, collect())->contains(fn ($link) => $link->id !== $row->id));
            $reason = $ambiguous ? 'Liaison de dossier à vérifier'
                : $this->protection($row, $operation, $scheduled, $reported->has($operation?->id));
            $links[$row->id] = [$operation, $scheduled, $reason];
        }

        return $links;
    }

    private function protection(LotAppointment $row, ?DossierOperation $op, Collection $visits, bool $reported): ?string
    {
        if ($row->added_to_global_plus || $row->global_plus_demand_id || $row->global_plus_intervention_id
            || $row->global_plus_created_at || $row->global_plus_status || $op?->has_global_export
            || $visits->contains('global_plus_review_pending', true)) {
            return 'Envoi Global+ existant ou en cours';
        }
        if ($op && (! $op->dossier || $op->dossier->trashed())) {
            return 'Dossier supprimé';
        }
        if ($op && ($op->dossier->billing_review_required || $op->dossier->billings_exists || $op->legacy_status === 'DOSSIERS FACTURER')) {
            return 'Facturation existante ou à vérifier';
        }
        if ($reported || $op?->report_document_id || $op?->capcee_reports_exists || $op?->control_submitted_at
            || $op?->control_validated_at || $op?->inspected_on || $op?->control_outcome || $op?->visit_appointment_id
            || $row->physical_satisfaction !== null || $row->contact_satisfaction !== null || $row->contact_processed_at
            || $row->status === LotAppointment::STATUS_CONTACT_PROCESSED
            || ($op && filled($op->legacy_status) && ! in_array(DossierStatusCatalog::describe($op->legacy_status)['key'], ['pending', 'problem', 'awaiting_visit'], true))) {
            return 'Visite, contact ou contrôle déjà traité, ou dossier clos';
        }
        if ($visits->contains(fn ($visit) => in_array($visit->external_source, ['mar', 'mymar'], true))) {
            return 'RDV géré dans MYMAR';
        }

        return null;
    }
}
