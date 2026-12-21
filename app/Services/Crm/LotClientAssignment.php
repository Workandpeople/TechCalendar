<?php

namespace App\Services\Crm;

use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LotClientAssignment
{
    public static function authorize(User $actor): void
    {
        abort_unless(! $actor->isExternal() && ! $actor->trashed() && ! $actor->must_change_password
            && ($actor->admin || $actor->role === 0), 403);
    }

    public function update(User $actor, Lot $lot, array $attributes, array $tracking = [], ?int $source = null, ?string $confirmation = null): ?array
    {
        self::authorize($actor);

        return DB::transaction(function () use ($actor, $lot, $attributes, $tracking, $source, $confirmation): ?array {
            $locked = Lot::query()->lockForUpdate()->findOrFail($lot->id);
            $previous = $locked->delegataire_id;
            $previousName = $locked->name;
            $previousKind = $locked->client?->kind;
            $replacement = null;
            if (config('crm.v2_enabled') && $source !== null) {
                $replacement = app(LotServiceReplacement::class)->apply($actor, $locked, $source, (int) $attributes['service_id'], $confirmation);
                $attributes['service_id'] = $replacement['service_id'];
            }
            $locked->fill($attributes);
            if (! $replacement && $locked->isDirty('service_id')) {
                if (config('crm.v2_enabled') && (Lot::isArchivedStatus($locked->status) || $locked->appointments()->exists())) {
                    throw ValidationException::withMessages(['service_id' => 'Sélectionnez la fiche à remplacer et confirmez l’aperçu.']);
                }
                if (! config('crm.v2_enabled') && $locked->appointments()->whereNotNull('engagement_date')->exists()) {
                    throw ValidationException::withMessages(['service_id' => 'Ce lot contient des fiches déterminées par date d’engagement. Leur prestation ne peut pas être remplacée en bloc.']);
                }
            }
            $linked = $locked->appointments()->where('source', LotAppointment::SOURCE_CRM_LINK);
            if ($locked->isDirty($replacement ? ['delegataire_id'] : ['delegataire_id', 'service_id']) && (clone $linked)->exists()) {
                throw ValidationException::withMessages(['lot' => 'Les dossiers CRM rattachés doivent conserver leur délégataire. Pour changer de fiche, utilisez le remplacement avec confirmation.']);
            }
            if ($locked->isDirty('type') && (($locked->isContactOnly() && (clone $linked)->where('processing_mode', LotAppointment::PROCESSING_MODE_PHYSICAL)->exists())
                || ($locked->isPhysicalOnly() && (clone $linked)->where('processing_mode', LotAppointment::PROCESSING_MODE_CONTACT)->exists()))) {
                throw ValidationException::withMessages(['type' => 'Le nouveau type de lot ne couvre pas le mode de traitement de certains dossiers rattachés.']);
            }
            $locked->save();
            app(LotClientTracking::class)->save($locked, $tracking);
            $locked->unsetRelation('client');
            if (config('crm.v2_enabled') && $previousName !== $locked->name) {
                Dossier::query()->where(fn ($query) => $query
                    ->whereHas('operations.lotAppointments', fn ($rows) => $rows->where('lot_id', $locked->id))
                    ->orWhereHas('appointments.lotAppointments', fn ($rows) => $rows->where('lot_id', $locked->id))
                    ->orWhere(fn ($owned) => $owned->where('source', 'lot')->whereIn('source_reference', $locked->appointments()->select('id'))))
                    ->whereDoesntHave('operations.lotAppointments', fn ($rows) => $rows
                        ->where('lot_id', $locked->id)->where('source', LotAppointment::SOURCE_CRM_LINK))
                    ->orderBy('id')->lockForUpdate()->chunkById(100, function ($dossiers) use ($locked, $actor): void {
                        foreach ($dossiers as $dossier) {
                            $dossier->update(['legacy_lot_name' => $locked->name]);
                            $dossier->increment('version');
                            $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'lot_renamed',
                                'body' => 'Lot renommé : '.$locked->name.'.']);
                        }
                    });
            }
            if (config('crm.v2_enabled') && (string) $previous !== (string) $locked->delegataire_id) {
                Dossier::query()->where('source', 'lot')
                    ->whereIn('source_reference', $locked->appointments()->select('id'))
                    ->lockForUpdate()->chunkById(100, function ($dossiers) use ($actor, $locked, $previous, $previousKind): void {
                        $owner = $locked->client;
                        $field = ($owner?->kind ?? $previousKind) === 'client' ? 'client_id' : 'delegataire_id';
                        foreach ($dossiers as $dossier) {
                            $changes = [$field => $locked->delegataire_id];
                            $other = $field === 'client_id' ? 'delegataire_id' : 'client_id';
                            if ($previous !== null && $previous === $dossier->$other) {
                                $changes[$other] = null;
                            }
                            $dossier->update(DossierContacts::fillMissingSnapshots($changes));
                            $dossier->increment('version');
                            $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'client_assignment',
                                'body' => 'Client mis à jour depuis le lot '.$locked->name.'.']);
                        }
                    });
            }
            if ($replacement) {
                app(LotDossiers::class)->syncLot($locked, $replacement['rows']);
            }
            $lot->refresh();

            return $replacement['summary'] ?? null;
        }, 3);
    }
}
