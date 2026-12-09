<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierOperation;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\Service;
use App\Models\User;
use App\Services\LotImportLocation;
use App\Services\LotStatusService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LotDossierMembership
{
    public const MAX_SELECTION = 500;

    public function __construct(private LotStatusService $statuses) {}

    public static function allows(User $actor): bool
    {
        return $actor->can('viewAny', Dossier::class) && ($actor->admin || $actor->role === 0);
    }

    public static function rowsForDossier(Dossier $dossier): Builder
    {
        $operations = $dossier->operations()->select('id');

        return LotAppointment::query()->where(fn (Builder $rows) => $rows
            ->whereIn('dossier_operation_id', $operations)
            ->orWhereIn('appointment_id', DB::table('appointments')->whereIn('dossier_operation_id', $operations)->select('id'))
            ->orWhereIn(DB::raw('CAST(lot_appointments.id AS CHAR)'), $dossier->operations()->where('source', 'lot')->select('source_reference'))
            ->when($dossier->source === 'lot' && ctype_digit((string) $dossier->source_reference),
                fn (Builder $rows) => $rows->orWhere('lot_appointments.id', (int) $dossier->source_reference)));
    }

    private function withoutLot(Builder $query): Builder
    {
        return $query->whereDoesntHave('operations.lotAppointments')
            ->whereNotExists(fn ($legacy) => $legacy->selectRaw('1')->from('dossier_operations as appointment_operation')
                ->join('appointments as linked_appointment', 'linked_appointment.dossier_operation_id', '=', 'appointment_operation.id')
                ->join('lot_appointments as linked_row', 'linked_row.appointment_id', '=', 'linked_appointment.id')
                ->whereColumn('appointment_operation.dossier_id', 'dossiers.id'))
            ->whereNotExists(fn ($legacy) => $legacy->selectRaw('1')->from('dossier_operations as lot_source')
                ->join('lot_appointments as source_row', DB::raw('CAST(source_row.id AS CHAR)'), '=', 'lot_source.source_reference')
                ->whereColumn('lot_source.dossier_id', 'dossiers.id')->where('lot_source.source', 'lot'))
            ->whereNotExists(fn ($legacy) => $legacy->selectRaw('1')->from('lot_appointments as owned_row')
                ->whereColumn(DB::raw('CAST(owned_row.id AS CHAR)'), 'dossiers.source_reference')->where('dossiers.source', 'lot'));
    }

    public function candidates(int $delegataireId, int $serviceId, string $search = ''): Builder
    {
        $query = $this->withoutLot(Dossier::query())->where('delegataire_id', $delegataireId)
            ->has('operations', '=', 1, 'and', fn (Builder $operations) => $operations->where('service_id', $serviceId));
        if ($search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(function (Builder $query) use ($pattern, $search): void {
                foreach (['reference', 'company_name', 'first_name', 'last_name', 'postal_code', 'city'] as $column) {
                    $query->orWhereRaw("$column LIKE ? ESCAPE '!'", [$pattern]);
                }
                $query->orWhereRaw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
                if (preg_match('/^#?([1-9][0-9]{0,14})$/D', $search, $match)) {
                    $query->orWhere('dossiers.id', (int) $match[1]);
                }
            });
        }

        return $query->orderByDesc('id');
    }

    public function candidateLots(Dossier $dossier): Builder
    {
        return Lot::query()->where('delegataire_id', $dossier->delegataire_id)
            ->whereHas('client', fn (Builder $organisation) => $organisation->active()->where('kind', 'delegataire'))
            ->whereHas('service', fn (Builder $service) => $service->catalog())
            ->where('status', '!=', Lot::STATUS_ARCHIVED)
            ->whereIn('service_id', $dossier->operations()->whereNotNull('service_id')->select('service_id')
                ->groupBy('service_id')->havingRaw('COUNT(*) = 1'));
    }

    public function create(User $actor, array $metadata, array $dossierIds): Lot
    {
        abort_unless(self::allows($actor), 403);

        return DB::transaction(function () use ($actor, $metadata, $dossierIds): Lot {
            $delegataire = ExternalDelegataire::query()->active()->where('kind', 'delegataire')->find($metadata['delegataire_id']);
            if (! $delegataire) {
                throw ValidationException::withMessages(['delegataire_id' => 'Sélectionne un délégataire actif.']);
            }
            $type = $metadata['type'];
            $lot = Lot::query()->create([
                'name' => $metadata['name'], 'type' => $type, 'service_id' => $metadata['service_id'],
                'delegataire' => $delegataire->name, 'delegataire_id' => $delegataire->id,
                'received_at' => $metadata['received_at'], 'source' => LotAppointment::SOURCE_CRM_LINK,
                'status' => Lot::STATUS_IN_PROGRESS, 'created_by' => $actor->id,
                'sampling_percentage' => Lot::requiresSamplingPercentageFor($type) ? $metadata['sampling_percentage'] : null,
                'physical_sampling_percentage' => $type === Lot::TYPE_HYBRID_LOCATION_CONTACT ? $metadata['physical_sampling_percentage'] : null,
                'contact_sampling_percentage' => $type === Lot::TYPE_HYBRID_LOCATION_CONTACT ? $metadata['contact_sampling_percentage'] : null,
            ]);
            $this->link($actor, $lot, $dossierIds, 'dossiers');

            return $lot;
        }, 3);
    }

    public function attach(User $actor, Dossier $dossier, int $lotId): Lot
    {
        abort_unless(self::allows($actor), 403);

        return DB::transaction(function () use ($actor, $dossier, $lotId): Lot {
            $lot = Lot::query()->lockForUpdate()->findOrFail($lotId);
            $this->link($actor, $lot, [$dossier->id], 'lot_id');

            return $lot;
        }, 3);
    }

    private function link(User $actor, Lot $lot, array $dossierIds, string $field): void
    {
        $service = Service::query()->catalog()->find($lot->service_id);
        if (! $service || Lot::isArchivedStatus($lot->status)
            || ! $lot->client()->active()->where('kind', 'delegataire')->exists()) {
            throw ValidationException::withMessages([$field => 'Le lot doit être ouvert et lié à une prestation et à un délégataire actifs.']);
        }

        $dossiers = Dossier::query()->whereKey($dossierIds)->orderBy('id')->lockForUpdate()->get();
        if ($dossiers->count() !== count($dossierIds)) {
            throw ValidationException::withMessages([$field => 'Un dossier sélectionné n’est plus disponible. Recharge la sélection.']);
        }
        // The dossier lock serializes both entry points, even when their target lots differ.
        $eligible = $this->candidates($lot->delegataire_id, $service->id)
            ->whereKey($dossierIds)->pluck('id')->flip();
        $allOperations = DossierOperation::query()->whereIn('dossier_id', $dossierIds)->orderBy('id')->lockForUpdate()->get();
        $operations = $allOperations->where('service_id', $service->id)->groupBy('dossier_id');
        $claimed = LotAppointment::query()->whereIn('dossier_operation_id', $allOperations->modelKeys())
            ->orderBy('id')->lockForUpdate()->pluck('dossier_operation_id')->flip();
        $claimedDossiers = $allOperations->filter(fn (DossierOperation $item) => $claimed->has($item->id))->pluck('dossier_id')->flip();
        $visits = Appointment::query()->whereIn('dossier_operation_id', $allOperations->where('service_id', $service->id)->modelKeys())
            ->where('status', Appointment::STATUS_SCHEDULED)->orderByDesc('starts_at')->orderByDesc('id')
            ->lockForUpdate()->get()->groupBy('dossier_operation_id');
        $rowNumber = (int) $lot->appointments()->max('row_number');
        if ($rowNumber + $dossiers->count() > 65535) {
            throw ValidationException::withMessages([$field => 'Le lot ne peut plus recevoir de nouvelles lignes.']);
        }
        foreach ($dossiers as $dossier) {
            $matching = $operations->get($dossier->id, collect());
            if ($matching->count() !== 1 || (int) $dossier->delegataire_id !== (int) $lot->delegataire_id || ! $eligible->has($dossier->id)) {
                throw ValidationException::withMessages([$field => "Le dossier {$dossier->reference} est déjà rattaché ou n’a pas une fiche unique pour cette prestation et ce délégataire."]);
            }
            $operation = $matching->first();
            if ($claimedDossiers->has($dossier->id)) {
                throw ValidationException::withMessages([$field => "Le dossier {$dossier->reference} vient d’être rattaché à un autre lot."]);
            }
            $scheduled = $visits->get($operation->id, collect());
            $future = $scheduled->filter(fn (Appointment $item) => $item->ends_at?->isFuture());
            if ($future->count() > 1 || $scheduled->contains(fn (Appointment $item) => in_array($item->external_source, ['mar', 'mymar'], true))) {
                throw ValidationException::withMessages([$field => "Le dossier {$dossier->reference} a des RDV multiples ou gérés par MYMAR. Vérifie sa fiche avant de le rattacher."]);
            }
            $state = DossierStatusCatalog::describe($operation->legacy_status)['key'];
            $appointment = $future->first() ?? (in_array($state, ['pending', 'problem', 'cancelled'], true)
                ? null : ($scheduled->firstWhere('id', $operation->visit_appointment_id) ?? $scheduled->first()));
            $satisfaction = match ($operation->control_outcome) {
                'satisfactory' => true, 'unsatisfactory' => false, default => null,
            };
            $physical = $appointment !== null || $operation->inspected_on !== null || $satisfaction !== null;
            if ($physical && $lot->isContactOnly()) {
                throw ValidationException::withMessages([$field => "Le dossier {$dossier->reference} a déjà un RDV physique ou une visite. Choisis un lot qui accepte les visites sur place."]);
            }
            $row = $lot->appointments()->make([
                'source' => LotAppointment::SOURCE_CRM_LINK, 'service_id' => $service->id,
                'appointment_id' => $appointment?->id, 'row_number' => ++$rowNumber,
                'external_reference' => $dossier->reference,
                'customer_name' => mb_substr($dossier->beneficiaryLabel(), 0, 255), 'company_name' => $dossier->company_name,
                'customer_first_name' => $dossier->first_name, 'customer_last_name' => $dossier->last_name,
                'customer_phone' => $dossier->phone ? mb_substr($dossier->phone, 0, 30) : null, 'customer_email' => $dossier->email,
                'site_name' => $dossier->site_name, 'installer_name' => $dossier->installer_name, 'installer_siren' => $dossier->installer_siren,
                ...$dossier->only(['beneficiary_address', 'beneficiary_postal_code', 'beneficiary_city']),
                'service_type' => $service->type, 'service_name' => $service->name, 'duration_minutes' => $service->average_duration_minutes,
                'status' => $physical ? LotAppointment::STATUS_PLACED : LotAppointment::STATUS_PENDING,
                'processing_mode' => $physical ? LotAppointment::PROCESSING_MODE_PHYSICAL : null,
                'physical_satisfaction' => $satisfaction,
                'physical_satisfaction_synced_at' => $satisfaction !== null ? now() : null,
            ]);
            LotImportLocation::applyDossierAddress($row, $dossier);
            // The lot table predates the CRM and has shorter display fields.
            foreach (['address' => 255, 'city' => 120, 'beneficiary_city' => 120] as $column => $limit) {
                if ($row->$column !== null) {
                    $row->$column = mb_substr($row->$column, 0, $limit);
                }
            }
            $row->forceFill(['dossier_operation_id' => $operation->id])->save();
            $dossier->increment('version');
            $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'lot_linked',
                'body' => 'Dossier rattaché au lot « '.$lot->name.' ». RDV et rapports conservés.',
                'changed_fields' => ['lot_id' => $lot->id, 'operation_id' => $operation->id]]);
        }
        // Imported row counts describe the source file, not manual additions.
        if ($lot->source === LotAppointment::SOURCE_CRM_LINK) {
            $lot->update(['total_rows' => $lot->appointments()->count()]);
        }
        $this->statuses->refresh($lot);
    }
}
