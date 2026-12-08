<?php

namespace App\Services\Crm;

use App\Models\Dossier;
use App\Models\DossierOperation;
use App\Models\LotAppointment;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class LinkedLotStatus
{
    public function __construct(private LinkedLotBooking $pairs, private DossierWorkflow $workflow) {}

    public function offer(User $actor, DossierOperation $source, ?string $previous, string $status): ?array
    {
        if ($status === 'awaiting_visit') {
            return null;
        }
        $target = $this->target($actor, $source);
        if ($target === null || $target->legacy_status !== $previous) {
            return null;
        }

        return ['dossier' => $source->dossier_id, 'operation' => $source->id, 'label' => $target->dossier->beneficiaryLabel(),
            'reference' => $target->dossier->reference, 'state' => DossierStatusCatalog::manualStates()[$status]['label'],
            'token' => Crypt::encryptString(json_encode([$actor->id, $source->id, $target->id, $target->dossier->version,
                $previous, $status, now()->addMinutes(10)->timestamp], JSON_THROW_ON_ERROR))];
    }

    public function confirm(User $actor, Dossier $dossier, DossierOperation $source, string $token): void
    {
        try {
            $proof = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw $this->stale();
        }
        if (! is_array($proof) || count($proof) !== 7) {
            throw $this->stale();
        }
        [$user, $operationId, $targetId, $version, $previous, $status, $expiry] = $proof;
        if ($actor->id !== $user || $source->id !== $operationId || $source->dossier_id !== $dossier->id || now()->timestamp >= $expiry
            || $status === 'awaiting_visit' || ! isset(DossierStatusCatalog::manualStates()[$status])) {
            throw $this->stale();
        }

        DB::transaction(function () use ($actor, $source, $targetId, $version, $previous, $status): void {
            $source = DossierOperation::query()->lockForUpdate()->findOrFail($source->id);
            Gate::forUser($actor)->authorize('update', $source->dossier);
            $target = $this->target($actor, $source, lock: true);
            if ($target?->id !== $targetId || $target->legacy_status !== $previous
                || DossierStatusCatalog::describe($source->legacy_status)['key'] !== $status) {
                throw $this->stale();
            }

            $this->workflow->changeStatus($actor, $target->dossier, $target, ['version' => $version, 'status' => $status]);
        }, 3);
    }

    private function target(User $actor, DossierOperation $source, bool $lock = false): ?DossierOperation
    {
        $rows = LotAppointment::query()->where('dossier_operation_id', $source->id)->with(['lot', 'crmOperation.dossier'])
            ->when($lock, fn ($rows) => $rows->lockForUpdate())->limit(2)->get();
        if ($rows->count() !== 1) {
            return null;
        }
        $neighbor = $this->pairs->statusNeighbor($rows->first(), $lock);
        $target = $neighbor?->crmOperation;

        return $target && $target->dossier_id !== $source->dossier_id && $target->dossier && Gate::forUser($actor)->allows('update', $target->dossier)
            ? $target : null;
    }

    private function stale(): ValidationException
    {
        return ValidationException::withMessages(['linked_status' => 'Le dossier voisin ou son état a changé. Aucun second dossier modifié.']);
    }
}
