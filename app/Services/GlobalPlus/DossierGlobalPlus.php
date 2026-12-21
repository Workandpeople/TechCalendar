<?php

namespace App\Services\GlobalPlus;

use App\Jobs\ExportDossierToGlobalPlus;
use App\Models\Appointment;
use App\Models\DossierOperation;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\LotAppointmentDocument;
use App\Models\User;
use App\Services\Crm\DossierInternalReference;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class DossierGlobalPlus
{
    public function __construct(private GlobalPlusAppointmentService $lots, private GlobalPlusClient $client) {}

    public function lotRow(DossierOperation $operation): ?LotAppointment
    {
        $rows = LotAppointment::query()->where(fn ($query) => $query->where('dossier_operation_id', $operation->id)
            ->orWhereHas('appointment', fn ($query) => $query->where('dossier_operation_id', $operation->id)))->limit(2)->get();
        if ($rows->count() > 1) {
            throw new RuntimeException('Plusieurs lignes de lot sont liées à cette fiche. Gérez Global+ depuis la ligne concernée.');
        }

        return $rows->first();
    }

    public function view(DossierOperation $operation, ?LotAppointment $row): array
    {
        $state = $operation->global_plus_export ?? [];
        $status = $row ? $row->global_plus_status : ($state['status'] ?? null);
        $demand = $row ? $row->global_plus_demand_id : ($state['demand_id'] ?? null);
        $reference = filled($demand) ? GlobalPlusDossierReference::recorded($operation, $demand) : null;
        $ready = $row ? ($row->isProcessedContact() || ($row->appointment !== null && $row->processing_mode === LotAppointment::PROCESSING_MODE_PHYSICAL))
            : $operation->source !== 'lot' && $this->appointment($operation) !== null;

        return ['status' => $status, 'reference' => $reference, 'demand_id' => $demand,
            'error' => $row ? $row->global_plus_error_message : ($state['error'] ?? null),
            'pending' => in_array($status, ['creation_pending', 'appointment_pending', 'documents_pending'], true),
            'can_send' => $ready && (in_array($status, [null, 'failed'], true) && ! $demand || $status === 'appointment_failed' && $demand),
            'can_sync' => (bool) $demand && in_array($status, ['created', 'appointment_sent', 'documents_synced', 'documents_failed'], true)];
    }

    public function references(DossierOperation $operation, ?LotAppointment $row): array
    {
        $projection = $row ?? $this->projection($operation, $this->appointment($operation));
        $references = $this->lots->referenceDataFor($projection);

        return [...$references, 'installer_name' => $projection->installer_name, 'installer_siren' => $projection->installer_siren];
    }

    public function recoverReference(DossierOperation $operation, ?LotAppointment $row, User $actor): array
    {
        $current = $this->view($operation, $row);
        if (blank($current['demand_id']) || $current['pending']) {
            throw new RuntimeException('Le dossier doit déjà être créé dans Global+ pour récupérer son numéro.');
        }
        if (filled($current['reference'])) {
            return $current;
        }

        $state = $operation->global_plus_export ?? [];
        $demandId = (string) $current['demand_id'];
        $interventionId = (string) ($row ? $row->global_plus_intervention_id : ($state['intervention_id'] ?? ''));
        $savedNumber = $row ? null : GlobalPlusDossierReference::extract(['numero' => $state['reference'] ?? null]);
        $number = $savedNumber ?? ($interventionId !== '' ? $this->client->demandNumber($demandId, $interventionId) : null);
        if ($number === null) {
            throw new RuntimeException('Le numéro n’a pas pu être vérifié dans Global+. Copiez le numéro affiché sur son dossier.');
        }

        GlobalPlusDossierReference::record($operation, $number, $demandId, $actor->id);

        return $this->view($operation, $row);
    }

    public function queue(DossierOperation $operation, User $actor, array $choices, bool $documentsOnly = false): void
    {
        DB::transaction(function () use ($operation, $actor, $choices, $documentsOnly): void {
            $operation = DossierOperation::query()->lockForUpdate()->findOrFail($operation->id);
            Gate::forUser($actor)->authorize('update', $operation->dossier);
            if ($this->lotRow($operation) || $operation->source === 'lot' || ! $this->lots->isConfigured()) {
                throw new RuntimeException('Envoi indisponible : vérifiez la configuration ou utilisez la ligne du lot.');
            }
            $current = $this->view($operation, null);
            $appointment = $this->appointment($operation);
            if (! ($documentsOnly ? $current['can_sync'] : $current['can_send'])) {
                throw new RuntimeException('Ce dossier ne peut pas être envoyé dans son état actuel.');
            }
            $state = $operation->global_plus_export ?? [];
            $token = (string) Str::uuid();
            $state = [...$state, 'token' => $token, 'status' => $documentsOnly ? 'documents_pending' : ($current['demand_id'] ? 'appointment_pending' : 'creation_pending'),
                'attempted' => false, 'error' => null, 'actor_id' => $actor->id, 'appointment_id' => $appointment?->id,
                'appointment_version' => $appointment ? $this->appointmentVersion($appointment) : null];
            $this->save($operation, $state);
            $connection = config('queue.default');
            ExportDossierToGlobalPlus::dispatch($operation->id, $token, $choices, $documentsOnly)->afterCommit()
                ->onConnection(in_array($connection, ['sync', 'deferred', 'background', 'null'], true) ? 'database' : $connection);
        }, 3);
    }

    public function execute(int $id, string $token, array $choices, bool $documentsOnly): void
    {
        $operation = DossierOperation::find($id);
        $state = $operation?->global_plus_export ?? [];
        if (! $operation || ($state['token'] ?? null) !== $token || ! in_array($state['status'], ['creation_pending', 'appointment_pending', 'documents_pending'], true)) {
            return;
        }
        try {
            $actor = User::find($state['actor_id']);
            if (! $actor || ! $operation->dossier || ! Gate::forUser($actor)->allows('update', $operation->dossier) || $this->lotRow($operation)) {
                throw new RuntimeException('Le dossier ou l’auteur n’est plus autorisé à poursuivre cet envoi.');
            }
            if ($documentsOnly) {
                $files = $this->lots->documentsPayload($this->projection($operation, null, withDocuments: true));
                $this->client->replaceDemandFiles($state['demand_id'], $files);
                $this->save($operation, [...$state, 'status' => 'documents_synced']);

                return;
            }
            $appointment = $this->appointment($operation);
            if (! $appointment || $appointment->id !== $state['appointment_id'] || $this->appointmentVersion($appointment) !== $state['appointment_version']) {
                throw new RuntimeException('Le rendez-vous a changé depuis la demande. Vérifiez le dossier avant de relancer.');
            }
            if (blank($state['demand_id'] ?? null)) {
                if ($state['attempted']) {
                    throw new RuntimeException('Création déjà tentée : vérifiez dans Global+ avant tout nouvel envoi.');
                }
                $payload = $this->lots->demandPayload($this->projection($operation, $appointment, (bool) ($choices['send_documents'] ?? false)), $choices + ['send_documents' => false]);
                $this->save($operation, $state = [...$state, 'attempted' => true]);
                $receipt = $this->client->createDemandReceipt($payload);
                $this->save($operation, $state = [...$state, 'demand_id' => $receipt['id'], 'reference' => $receipt['reference'], 'status' => 'appointment_pending']);
                $state['reference'] ??= $this->client->demandNumber($receipt['id']);
                GlobalPlusDossierReference::record($operation, $state['reference'], $receipt['id'], $actor->id);
            }
            $projection = $this->projection($operation, $appointment);
            $projection->forceFill(['global_plus_demand_id' => $state['demand_id'], 'global_plus_intervention_id' => $state['intervention_id'] ?? null]);
            $diagnostic = [];
            $intervention = $this->lots->resolveIntervention($projection, $diagnostic);
            $number = $state['reference'] ?? GlobalPlusDossierReference::extract($intervention);
            $this->save($operation, $state = [...$state, 'intervention_id' => (string) $intervention['id'], 'reference' => $number]);
            GlobalPlusDossierReference::record($operation, $number, $state['demand_id'], $actor->id);
            $verification = $this->lots->patchAndVerify($projection, (string) $intervention['id'], (int) $choices['controller_id']);
            if ($number === null && $verification['reference'] !== null) {
                $state['reference'] = $verification['reference'];
                GlobalPlusDossierReference::record($operation, $state['reference'], $state['demand_id'], $actor->id);
            }
            $this->save($operation, [...$state, 'status' => $verification['confirmed'] ? 'created' : 'appointment_sent']);
        } catch (Throwable $error) {
            $knownRejection = $error instanceof GlobalPlusApiException && in_array($error->statusCode(), [400, 401, 403, 404, 422], true);
            $this->save($operation, [...$state,
                'status' => $documentsOnly ? 'documents_failed' : (filled($state['demand_id'] ?? null) ? 'appointment_failed'
                    : ($state['attempted'] && ! $knownRejection ? 'creation_uncertain' : 'failed')),
                'error' => $error instanceof GlobalPlusApiException || $error::class === RuntimeException::class
                    || $error instanceof GlobalPlusAssignmentPendingException ? Str::limit($error->getMessage(), 500, '') : 'Traitement Global+ interrompu.']);
        }
    }

    public function fail(int $id, string $token): void
    {
        $operation = DossierOperation::find($id);
        $state = $operation?->global_plus_export ?? [];
        if ($operation && ($state['token'] ?? null) === $token && in_array($state['status'], ['creation_pending', 'appointment_pending', 'documents_pending'], true)) {
            $this->save($operation, [...$state, 'status' => match ($state['status']) {
                'documents_pending' => 'documents_failed',
                'appointment_pending' => 'appointment_failed',
                default => $state['attempted'] ? 'creation_uncertain' : 'failed',
            }, 'error' => 'Le traitement Global+ a été interrompu.']);
        }
    }

    private function save(DossierOperation $operation, array $state): void
    {
        $operation->forceFill(['global_plus_export' => $state])->save();
    }

    private function appointment(DossierOperation $operation): ?Appointment
    {
        return $operation->appointments()->where('status', Appointment::STATUS_SCHEDULED)->with('technician', 'service')->latest('starts_at')->latest('id')->first();
    }

    private function appointmentVersion(Appointment $appointment): string
    {
        return hash('sha256', json_encode($appointment->only(['starts_at', 'ends_at', 'technician_id', 'service_id']), JSON_THROW_ON_ERROR));
    }

    private function projection(DossierOperation $operation, ?Appointment $appointment, bool $withDocuments = false): LotAppointment
    {
        $operation->loadMissing(['service', 'dossier.client', 'dossier.delegataire']);
        $dossier = $operation->dossier;
        $owner = $dossier->delegataire ?? $dossier->client;
        // Adapt the shared Global+ request mapper without creating any lot or lot row.
        $projection = new LotAppointment([...$dossier->only(['company_name', 'site_name', 'installer_name', 'installer_siren',
            'address', 'city', 'postal_code', 'beneficiary_address', 'beneficiary_city', 'beneficiary_postal_code']),
            'internal_reference' => DossierInternalReference::businessValue($dossier->legacy_reference),
            'customer_first_name' => $dossier->first_name,
            'customer_last_name' => $dossier->last_name ?: $dossier->company_name, 'customer_name' => $dossier->beneficiaryLabel(),
            'company_name' => $dossier->company_name ?: $dossier->beneficiaryLabel(), 'customer_email' => $dossier->email, 'customer_phone' => $dossier->phone]);
        $context = new Lot(['name' => $dossier->legacy_lot_name, 'delegataire_id' => $owner?->id, 'delegataire' => $owner?->name]);
        $context->setRelation('client', $owner)->setRelation('service', $operation->service)->setRelation('coffracServiceAlias', null);
        $documents = collect();
        if ($withDocuments) {
            $files = $dossier->documents()->where(fn ($query) => $query->whereNull('dossier_operation_id')->orWhere('dossier_operation_id', $operation->id))
                ->orderBy('id')->limit(51)->get();
            if ($files->count() > 50 || $files->sum('size') > 15 * 1024 * 1024) {
                throw new RuntimeException('Le dossier dépasse 50 documents ou 15 Mo. Gérez les pièces volumineuses directement dans Global+.');
            }
            $documents = $files->map(fn ($file) => new LotAppointmentDocument(['disk' => 'local', 'path' => $file->path,
                'name' => $file->name, 'original_name' => basename($file->path), 'mime' => $file->mime_type]));
        }

        return $projection->setRelation('lot', $context)->setRelation('service', $operation->service)
            ->setRelation('crmOperation', $operation)
            ->setRelation('appointment', $appointment)->setRelation('documents', new Collection($documents->all()));
    }
}
