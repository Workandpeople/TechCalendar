<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierOperation;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\User;
use App\Services\Crm\DossierArchiving;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LotDeletion
{
    public function __construct(private readonly DossierArchiving $archiving) {}

    public function delete(User $actor, Lot $lot): Lot
    {
        return DB::transaction(function () use ($actor, $lot): Lot {
            $current = Lot::query()->lockForUpdate()->findOrFail($lot->id);
            $rows = $current->appointments()->orderBy('id')->lockForUpdate()
                ->get(['id', 'appointment_id', 'dossier_operation_id', 'status', 'source']);
            // These rows are memberships, not ownership of the original dossier or its appointments.
            $rows = $rows->reject(fn (LotAppointment $row) => $row->source === LotAppointment::SOURCE_CRM_LINK);
            if (! $actor->admin && $rows->contains(fn (LotAppointment $row) => $row->appointment_id
                || in_array($row->status, [LotAppointment::STATUS_PLACED, LotAppointment::STATUS_CONTACT_PROCESSED], true))) {
                throw ValidationException::withMessages(['lot' => 'Impossible de supprimer ce lot : des RDV ou des contacts sont déjà traités.']);
            }

            $appointmentIds = $rows->pluck('appointment_id')->filter()->unique()->values();
            if (config('crm.v2_enabled') && $rows->isNotEmpty()) {
                $operationIds = $rows->pluck('dossier_operation_id')->filter()
                    ->merge(Appointment::withTrashed()->whereKey($appointmentIds->all())->pluck('dossier_operation_id')->filter())
                    ->unique()->values();
                $operations = DossierOperation::query()->where(fn (Builder $query) => $query
                    ->whereKey($operationIds->all())
                    ->orWhere(fn (Builder $query) => $query->where('source', 'lot')->whereIn('source_reference', array_map('strval', $rows->modelKeys()))))
                    ->orderBy('id')->lockForUpdate()->get(['id', 'dossier_id']);
                $dossierIds = $operations->pluck('dossier_id')->unique()->all();
                $dossiers = Dossier::query()->whereKey($dossierIds)->orderBy('id')->lockForUpdate()->get();

                if ($dossierIds !== []) {
                    $this->assertExclusive($current, $operations->modelKeys(), $dossierIds, $appointmentIds->all());
                    $appointmentIds = $appointmentIds->merge(Appointment::query()
                        ->whereIn('dossier_operation_id', $operations->modelKeys())->pluck('id'))->unique()->values();
                }
                if (! $actor->admin && $appointmentIds->isNotEmpty()) {
                    throw ValidationException::withMessages(['lot' => 'Impossible de supprimer ce lot : ses dossiers ont déjà des RDV.']);
                }
                foreach ($dossiers as $dossier) {
                    $this->archiving->delete($actor, $dossier, $dossier->version, 'Suppression du lot « '.$current->name.' » (#'.$current->id.').');
                }
            }

            if ($appointmentIds->isNotEmpty()) {
                Appointment::query()->whereKey($appointmentIds->all())->delete();
            }
            $current->delete();

            return $current;
        }, 3);
    }

    private function assertExclusive(Lot $lot, array $operationIds, array $dossierIds, array $directAppointmentIds): void
    {
        $extraOperations = DossierOperation::query()->whereIn('dossier_id', $dossierIds)->whereKeyNot($operationIds)->exists();
        $sourceRows = DossierOperation::query()->whereKey($operationIds)->where('source', 'lot')
            ->pluck('source_reference')->filter(fn ($reference) => ctype_digit((string) $reference))->map(fn ($reference) => (int) $reference);
        $sharedRows = LotAppointment::query()->where('lot_id', '!=', $lot->id)->where(fn (Builder $query) => $query
            ->whereIn('dossier_operation_id', $operationIds)->orWhereIn('appointment_id', $directAppointmentIds)
            ->orWhereIn('appointment_id', Appointment::withTrashed()->select('id')->whereIn('dossier_operation_id', $operationIds))
            ->orWhereKey($sourceRows->all()))->exists();
        if ($extraOperations || $sharedRows) {
            throw ValidationException::withMessages(['lot' => 'Suppression bloquée : un dossier est lié à un autre lot ou contient une prestation hors de ce lot. Rien n’a été supprimé.']);
        }
    }
}
