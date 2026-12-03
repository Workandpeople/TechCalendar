<?php

namespace App\Services\Crm;

use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\User;
use App\Services\CoffracAppointmentService;
use App\Support\CommentContent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class LotFollowUp
{
    public function preview(User $actor, LotAppointment $row): array
    {
        Gate::forUser($actor)->authorize('viewAny', Dossier::class);
        $row->load(['crmOperation.dossier', 'appointment.dossierOperation.dossier']);
        $dossier = ($row->appointment?->dossierOperation ?? $row->crmOperation)?->dossier;
        if ($dossier) {
            Gate::forUser($actor)->authorize('view', $dossier);
        }
        $lotNotes = $row->activities()->when($dossier, fn ($query) => $query->whereNull('dossier_activity_id'))
            ->latest('id')->limit(4)->get(['body', 'created_at', 'recall_at']);
        $comments = $dossier?->comments()->latest('id')->limit(4)->get(['body', 'created_at']);
        $items = collect($lotNotes)->concat($comments ?? [])->sortByDesc('created_at')->take(4)->map(fn ($item) => [
            'text' => \Illuminate\Support\Str::limit(CommentContent::text($item->body), 400),
            'date' => $item->created_at?->format('d/m/Y H:i'),
            'recall' => $item->recall_at?->format('d/m/Y H:i'),
        ])->values();
        if ($items->isEmpty() && filled($row->comment)) {
            $items->push(['text' => \Illuminate\Support\Str::limit(CommentContent::text($row->comment), 400), 'date' => null, 'recall' => null]);
        }

        return ['items' => $items];
    }

    public function authorize(User $actor): void
    {
        abort_unless(config('crm.v2_enabled') && ! $actor->trashed() && ! $actor->isExternal()
            && ! $actor->must_change_password && ($actor->admin || $actor->role === 0), 403);
    }

    public function context(User $actor, LotAppointment $row, bool $notesOnly = false): array
    {
        $notesOnly ? Gate::forUser($actor)->authorize('viewAny', Dossier::class) : $this->authorize($actor);
        $row->load(['lot', 'crmOperation.dossier', 'appointment.dossierOperation.dossier']);
        $operation = $row->appointment?->dossierOperation ?? $row->crmOperation;
        $dossier = $operation?->dossier;
        if ($dossier) {
            Gate::forUser($actor)->authorize('view', $dossier);
        }
        $editable = ! $notesOnly && $dossier && ! $dossier->trashed() && ! Lot::isArchivedStatus($row->lot->status);
        $editValues = $row->only(['internal_reference', 'company_name', 'site_name', 'installer_name', 'installer_siren',
            'customer_first_name', 'customer_last_name', 'customer_phone', 'customer_email',
            'address', 'postal_code', 'city', 'beneficiary_address', 'beneficiary_postal_code', 'beneficiary_city']);
        if ($dossier && ! $dossier->trashed()) {
            $editValues = [...$editValues, ...$dossier->only(['company_name', 'site_name', 'installer_name', 'installer_siren',
                'address', 'postal_code', 'city', 'beneficiary_address', 'beneficiary_postal_code', 'beneficiary_city']),
                'customer_first_name' => $dossier->first_name, 'customer_last_name' => $dossier->last_name,
                'customer_phone' => $dossier->phone, 'customer_email' => $dossier->email];
        }

        return ['row_version' => $this->version($row), 'version' => $editable ? $dossier->version : null,
            'edit_version' => hash('sha256', json_encode($row->getRawOriginal(), JSON_THROW_ON_ERROR)), 'edit_values' => $editValues,
            'read_only' => Lot::isArchivedStatus($row->lot->status) || ($dossier && ($notesOnly || $dossier->trashed())),
            'dossier_url' => $dossier ? route('v2.dossiers.show', $dossier) : null,
            'prepare_url' => ! $notesOnly && ! $dossier && Gate::forUser($actor)->allows('create', Dossier::class) && LotDossiers::canPrepare($row, $row->lot)
                ? route('planner.book.lots.appointments.dossier.prepare', $row) : null,
            'status' => $operation ? DossierStatusCatalog::describe($operation->legacy_status)['key'] : null,
            'status_options' => $editable ? collect(DossierStatusCatalog::manualStates())->map(fn ($value) => $value['label'])->all() : [],
            'reschedule_url' => $editable && $operation->service_id && ! $row->excluded_from_lot_stats ? route('v2.dossiers.appointments.reschedule', [$dossier, $operation]) : null,
            'planning_url' => $editable && $operation->service_id && ! $row->excluded_from_lot_stats ? route('planner.book', ['crm_appointment_id' => 'rebook-'.$operation->id]) : null,
            'message' => $operation ? null : 'Cette ligne reste dans le lot. Sa fiche CRM sera créée lors de sa planification physique.',
            'activities' => $row->activities()->with('author')->latest('id')->limit(100)->get()->map(fn ($activity) => [
                'id' => $activity->id, 'body' => $activity->body, 'author' => $activity->author?->full_name ?: 'Utilisateur supprimé',
                'created_at' => $activity->created_at->toIso8601String(),
                'recall_at' => $activity->recall_at?->toIso8601String(),
            ])->all()];
    }

    public function save(User $actor, LotAppointment $row, array $data, bool $notesOnly = false): array
    {
        $notesOnly ? Gate::forUser($actor)->authorize('viewAny', Dossier::class) : $this->authorize($actor);
        if ($notesOnly) {
            $data = ['row_version' => $data['row_version'], 'comment' => $data['comment']];
        }
        DB::transaction(function () use ($actor, $row, $data, $notesOnly): void {
            $row = LotAppointment::query()->lockForUpdate()->findOrFail($row->id);
            $lot = Lot::query()->lockForUpdate()->findOrFail($row->lot_id);
            if (Lot::isArchivedStatus($lot->status)) {
                throw ValidationException::withMessages(['lot' => 'Le lot est archivé. Son suivi est conservé en lecture seule.']);
            }
            if (! hash_equals($this->version($row), $data['row_version'])) {
                throw ValidationException::withMessages(['row_version' => 'Cette ligne a été modifiée. Fermez puis rouvrez son détail.']);
            }
            $operation = $row->appointment?->dossierOperation ?? $row->crmOperation;
            $dossier = $operation ? Dossier::query()->lockForUpdate()->findOrFail($operation->dossier_id) : null;
            if ($dossier) {
                if ($notesOnly) {
                    throw ValidationException::withMessages(['comment' => 'Une fiche CRM existe désormais. Rouvrez ce dossier pour écrire le commentaire.']);
                }
                Gate::forUser($actor)->authorize('update', $dossier);
                if ($dossier->version !== (int) ($data['version'] ?? 0)) {
                    throw ValidationException::withMessages(['version' => 'Le dossier a changé. Fermez puis rouvrez son détail.']);
                }
            }
            if (filled($data['status'] ?? null)) {
                if (! $dossier) {
                    throw ValidationException::withMessages(['status' => 'Cette ligne échantillonnée doit être planifiée avant de changer un état CRM.']);
                }
                if ($data['status'] === 'problem') {
                    app(DossierWorkflow::class)->reportProblem($actor, $dossier, $operation, [
                        'version' => $dossier->version, 'appointment_id' => $row->appointment_id,
                        'comment' => $data['comment'] ?? 'Problème RDV signalé depuis le lot.',
                        'problem_type' => filled($data['recall_date'] ?? null) ? CoffracAppointmentService::PROBLEM_TYPE_CALLBACK : CoffracAppointmentService::PROBLEM_TYPE_RENVOI_CLIENT,
                        'recall_date' => $data['recall_date'] ?? null, 'recall_time' => $data['recall_time'] ?? null,
                        'client_visible' => false, 'delegataire_visible' => false,
                    ]);
                } else {
                    app(DossierWorkflow::class)->changeStatus($actor, $dossier, $operation, ['version' => $dossier->version, 'status' => $data['status']]);
                }
                $dossier->refresh();
            }
            if (filled($data['comment'] ?? null) || filled($data['status'] ?? null)) {
                $body = filled($data['comment'] ?? null) ? CommentContent::forStorage($data['comment'], 'comment')
                    : 'État modifié depuis le lot : '.DossierStatusCatalog::manualStates()[$data['status']]['label'].'.';
                $recall = filled($data['recall_date'] ?? null) ? AppointmentDateTime::parse($data['recall_date'].' '.($data['recall_time'] ?? '00:00')) : null;
                $activity = $row->activities()->create(['author_id' => $actor->id, 'body' => $body, 'recall_at' => $recall]);
                if ($dossier) {
                    if (($data['status'] ?? null) === 'problem') {
                        $activity->update(['dossier_activity_id' => $dossier->activities()->where('kind', 'comment')->latest('id')->value('id')]);
                    } else {
                        $mirrored = $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'comment',
                            'body' => $body.($recall ? "\nRappel prévu le ".$recall->format('d/m/Y à H:i').'.' : ''),
                            'client_visible' => false, 'delegataire_visible' => false,
                            'changed_fields' => ['lot_activity_id' => $activity->id, 'operation_id' => $operation->id]]);
                        $activity->update(['dossier_activity_id' => $mirrored->id]);
                        $dossier->increment('version');
                    }
                }
            }
            $row->touch();
        }, 3);

        return $this->context($actor, $row->fresh(), $notesOnly);
    }

    private function version(LotAppointment $row): string
    {
        return hash('sha256', json_encode([$row->getRawOriginal(), $row->activities()->max('id')], JSON_THROW_ON_ERROR));
    }
}
