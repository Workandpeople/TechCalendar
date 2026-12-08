<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierOperation;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Services\LotImportLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LotDossiers
{
    public function syncLot(Lot $lot): void
    {
        if (! config('crm.v2_enabled')) {
            return;
        }
        $lot->appointments()->whereNull('dossier_operation_id')->where(function ($query) use ($lot): void {
            if ($lot->type === Lot::TYPE_FULL_CONTROL) {
                $query->whereRaw('1 = 1');
            } else {
                $query->whereNotNull('appointment_id');
            }
        })->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                $this->ensure($row);
            }
        });
    }

    public static function canPrepare(LotAppointment $row, Lot $lot): bool
    {
        return $lot->supportsPhysicalProcessing()
            && ! Lot::isArchivedStatus($lot->status)
            && ! $row->excluded_from_lot_stats
            && $row->appointment_id === null
            && $row->processing_mode !== LotAppointment::PROCESSING_MODE_CONTACT
            && $row->physical_satisfaction === null
            && $row->contact_satisfaction === null
            && $row->contact_processed_at === null
            && (bool) ($row->service_id ?: $lot->service_id)
            && in_array($row->status, [LotAppointment::STATUS_PENDING, LotAppointment::STATUS_NEEDS_REVIEW], true);
    }

    public function prepare(LotAppointment $row): DossierOperation
    {
        return $this->ensure($row, planning: true, prepare: true)
            ?? throw ValidationException::withMessages([
                'lot_appointment_id' => 'Cette ligne ne peut pas être ouverte comme fiche à planifier. Vérifie le type de lot, la prestation et l’état de la ligne.',
            ]);
    }

    /** Local, idempotent projection. Never books a visit or calls a source CRM. */
    public function ensure(LotAppointment $row, bool $planning = false, bool $prepare = false): ?DossierOperation
    {
        if (! config('crm.v2_enabled')) {
            return null;
        }

        return DB::transaction(function () use ($row, $planning, $prepare): ?DossierOperation {
            $row = LotAppointment::query()->lockForUpdate()->findOrFail($row->id);
            $lot = Lot::query()->lockForUpdate()->findOrFail($row->lot_id);
            $appointment = $row->appointment_id ? Appointment::withTrashed()->find($row->appointment_id) : null;
            if ($appointment?->dossier_operation_id) {
                if ($row->dossier_operation_id && $row->dossier_operation_id !== $appointment->dossier_operation_id) {
                    throw ValidationException::withMessages(['lot_appointment_id' => 'Deux fiches sont liées à cette ligne. Aucun rattachement automatique effectué.']);
                }
                $row->forceFill(['dossier_operation_id' => $appointment->dossier_operation_id])->saveQuietly();

                return DossierOperation::query()->findOrFail($appointment->dossier_operation_id);
            }
            if ($row->dossier_operation_id) {
                if ($appointment) {
                    DB::table('appointments')->where('id', $appointment->id)->whereNull('dossier_operation_id')
                        ->update(['dossier_operation_id' => $row->dossier_operation_id]);
                }

                return DossierOperation::query()->findOrFail($row->dossier_operation_id);
            }
            if ($prepare && ! self::canPrepare($row, $lot)) {
                return null;
            }
            $serviceId = $appointment?->service_id ?: ($row->service_id ?: $lot->service_id);
            if (! $serviceId || (! $planning && ! $appointment && $lot->type !== Lot::TYPE_FULL_CONTROL)) {
                return null;
            }
            if ($row->source === 'coffrac' && filled($row->external_reference)) {
                $collected = Dossier::withTrashed()->where('source', 'coffrac')->where('source_reference', $row->external_reference)->first();
                if ($collected) {
                    $matches = $collected->operations()->where('service_id', $serviceId)->limit(2)->get();
                    if ($collected->trashed() || $matches->count() !== 1) {
                        if ($planning) {
                            throw ValidationException::withMessages(['lot_appointment_id' => 'Le dossier Cofrac existe déjà mais sa fiche ne peut pas être rapprochée sans ambiguïté. Aucun doublon créé.']);
                        }

                        return null;
                    }
                    $row->forceFill(['dossier_operation_id' => $matches->first()->id])->saveQuietly();
                    if ($appointment) {
                        DB::table('appointments')->where('id', $appointment->id)->whereNull('dossier_operation_id')
                            ->update(['dossier_operation_id' => $matches->first()->id]);
                    }

                    return $matches->first();
                }
            }
            $dossier = Dossier::withTrashed()->where('source', 'lot')->where('source_reference', (string) $row->id)->lockForUpdate()->first();
            if ($dossier?->trashed()) {
                if ($planning) {
                    throw ValidationException::withMessages(['lot_appointment_id' => 'Ce dossier a été supprimé. Un gérant doit le restaurer avant de placer un rendez-vous.']);
                }

                return null;
            }
            if (! $dossier) {
                $owners = $lot->delegataire_id ? collect([$lot->delegataire_id]) : ExternalDelegataire::query()
                    ->where('name', $lot->delegataire)->get(['id', 'name'])
                    ->filter(fn ($owner) => $owner->name === $lot->delegataire)->pluck('id');
                $owner = $owners->count() === 1 ? ExternalDelegataire::find($owners->first()) : null;
                $attributes = $this->attributes($row);
                $dossier = Dossier::create([...$attributes, 'reference' => 'DOS-LOT-'.$row->id,
                    'source' => 'lot', 'source_reference' => (string) $row->id, 'legacy_lot_name' => $lot->name,
                    'created_by' => $lot->created_by, 'delegataire_id' => $owner?->kind === 'delegataire' ? $owner->id : null,
                    'client_id' => $owner?->kind === 'client' ? $owner->id : null]);
                $precision = LotImportLocation::planningMetadata($row)['location_precision'];
                $dossier->forceFill(['inspection_geocode' => DossierLocation::metadata($dossier,
                    ['latitude' => $row->latitude, 'longitude' => $row->longitude, 'precision' => $precision])])->save();
                $dossier->activities()->create(['author_id' => $lot->created_by, 'kind' => 'created',
                    'body' => 'Dossier créé depuis le lot '.$lot->name.'. Référence interne : '.($row->internalReference() ?: 'non renseignée').'.']);
                if (filled($row->comment)) {
                    $dossier->activities()->create(['author_id' => $lot->created_by, 'kind' => 'comment', 'body' => $row->comment]);
                }
            }
            $operation = $dossier->operations()->firstOrCreate(['source' => 'lot', 'source_reference' => (string) $row->id], ['service_id' => $serviceId]);
            if ($operation->wasRecentlyCreated) {
                $status = match ($appointment?->status) {
                    Appointment::STATUS_SCHEDULED => 'RDV ATTENTE VISITE', Appointment::STATUS_PROBLEM => 'PROBLÈME RENDEZ-VOUS',
                    Appointment::STATUS_CANCELLED => 'DOSSIER ANNULE', default => $row->physical_satisfaction !== null ? 'RDV VISITE' : 'PRISE DE RDV',
                };
                $operation->forceFill(['legacy_status' => $status])->saveQuietly();
            }
            if ($appointment && ! $appointment->dossier_operation_id) {
                DB::table('appointments')->where('id', $appointment->id)->whereNull('dossier_operation_id')->update(['dossier_operation_id' => $operation->id]);
            }
            $row->forceFill(['dossier_operation_id' => $operation->id])->saveQuietly();
            foreach ($row->activities()->whereNull('dossier_activity_id')->orderBy('id')->get() as $activity) {
                $mirrored = $dossier->activities()->create(['author_id' => $activity->author_id, 'kind' => 'comment',
                    'body' => $activity->body.($activity->recall_at ? "\nRappel prévu le ".$activity->recall_at->format('d/m/Y à H:i').'.' : ''),
                    'client_visible' => false, 'delegataire_visible' => false,
                    'changed_fields' => ['lot_activity_id' => $activity->id, 'operation_id' => $operation->id]]);
                $activity->update(['dossier_activity_id' => $mirrored->id]);
            }

            return $operation;
        }, 3);
    }

    public function attributes(LotAppointment $row): array
    {
        $data = $row->only(['company_name', 'site_name', 'customer_email', 'installer_name', 'installer_siren',
            'address', 'postal_code', 'city', 'beneficiary_address', 'beneficiary_postal_code', 'beneficiary_city']);
        unset($data['customer_email']);

        return [...$data, 'company_name' => $row->company_name ? Str::limit($row->company_name, 190, '') : null,
            'installer_name' => $row->installer_name ? Str::limit($row->installer_name, 190, '') : null,
            'site_name' => $row->site_name ? Str::limit($row->site_name, 190, '') : null,
            'first_name' => $row->customer_first_name, 'last_name' => $row->customer_last_name ?: ($row->company_name ? null : Str::limit($row->customer_name, 120, '')),
            'email' => $row->customer_email ? Str::limit($row->customer_email, 190, '') : null,
            'phone' => $row->customer_phone, 'address' => $row->address ?? '', 'city' => $row->city ?? ''];
    }

    public function syncInspectionAddress(Dossier $dossier): void
    {
        if (! config('crm.v2_enabled') || mb_strlen($dossier->address ?? '') > 255 || mb_strlen($dossier->city ?? '') > 120) {
            return;
        }
        $operations = $dossier->operations()->pluck('id');
        if ($operations->isEmpty()) {
            return;
        }
        $rows = LotAppointment::query()->whereIn('dossier_operation_id', $operations)
            ->whereHas('lot', fn ($query) => $query->where('status', '!=', Lot::STATUS_ARCHIVED))
            ->with('appointment:id,dossier_operation_id')->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            if ($row->appointment?->dossier_operation_id && $row->appointment->dossier_operation_id !== $row->dossier_operation_id) {
                continue;
            }
            LotImportLocation::applyDossierAddress($row, $dossier);
            if ($row->isDirty()) {
                $row->save();
            }
        }
    }

    public static function applyVerifiedInspectionAddress(LotAppointment $row, Dossier $dossier): void
    {
        if (mb_strlen($dossier->address ?? '') <= 255 && mb_strlen($dossier->city ?? '') <= 120
            && DossierLocation::coordinates($dossier) !== null) {
            LotImportLocation::applyDossierAddress($row, $dossier);
        }
    }

    public function attachPlacement(Dossier $dossier, DossierOperation $operation, Appointment $appointment): void
    {
        $explicitSource = $operation->source === 'lot' && ctype_digit((string) $operation->source_reference);
        $rows = LotAppointment::query()->where(function ($query) use ($operation, $explicitSource): void {
            $query->where('dossier_operation_id', $operation->id);
            if ($explicitSource) {
                $query->orWhere('id', (int) $operation->source_reference);
            }
        })->orderBy('id')->lockForUpdate()->limit(2)->get();
        $row = $rows->count() === 1 ? $rows->first() : null;
        if (! $row) {
            return;
        }
        if ($row->dossier_operation_id && $row->dossier_operation_id !== $operation->id) {
            throw ValidationException::withMessages(['lot_appointment_id' => 'Cette ligne est liée à une autre fiche. Aucun lien modifié.']);
        }
        $lot = Lot::query()->lockForUpdate()->findOrFail($row->lot_id);
        if (Lot::isArchivedStatus($lot->status) || $row->physical_satisfaction !== null || $row->contact_satisfaction !== null
            || $row->contact_processed_at !== null || $row->excluded_from_lot_stats) {
            return;
        }
        $previous = $row->appointment_id ? Appointment::withTrashed()->find($row->appointment_id) : null;
        if ($previous && $previous->dossier_operation_id !== $operation->id) {
            throw ValidationException::withMessages(['lot_appointment_id' => 'Cette ligne est désormais liée à un autre rendez-vous. Aucun lien modifié.']);
        }
        if ($row->appointment_id === null) {
            self::applyVerifiedInspectionAddress($row, $dossier);
        }
        $row->forceFill(['appointment_id' => $appointment->id, 'dossier_operation_id' => $operation->id,
            'status' => LotAppointment::STATUS_PLACED, 'processing_mode' => LotAppointment::PROCESSING_MODE_PHYSICAL])->save();
    }
}
