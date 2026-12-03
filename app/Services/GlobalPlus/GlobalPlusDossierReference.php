<?php

namespace App\Services\GlobalPlus;

use App\Models\DossierOperation;
use Illuminate\Support\Facades\DB;

final class GlobalPlusDossierReference
{
    public const FORMAT = '/^#?\s*([A-Z0-9]{2,12}-[0-9]{4,12})$/iD';

    public static function extract(mixed $payload): ?string
    {
        if (! is_array($payload)) {
            return null;
        }
        foreach (['numeroDossier', 'numeroDemande', 'numeroIntervention', 'numDossier', 'numDemande', 'numIntervention', 'numero', 'number', 'reference', 'referenceDossier'] as $field) {
            $value = $payload[$field] ?? data_get($payload, 'data.'.$field);
            if (is_string($value) && preg_match(self::FORMAT, trim($value), $matches)) {
                return $matches[1];
            }
        }

        return null;
    }

    public static function record(?DossierOperation $operation, ?string $number, string $demandId, ?int $authorId = null): void
    {
        if (! $operation || ! $number || ! config('crm.v2_enabled')) {
            return;
        }
        DB::transaction(function () use ($operation, $number, $demandId, $authorId): void {
            $dossier = $operation->dossier()->lockForUpdate()->first();
            if (! $dossier || $dossier->trashed() || $dossier->comments()->where('changed_fields->global_plus_demand_id', $demandId)->exists()) {
                return;
            }
            $dossier->activities()->create(['author_id' => $authorId, 'kind' => 'comment',
                'body' => 'Dossier créé dans Global+ : '.$number.'.', 'client_visible' => false, 'delegataire_visible' => false,
                'changed_fields' => ['global_plus_demand_id' => $demandId, 'global_plus_reference' => $number]]);
        }, 3);
    }

    public static function recorded(DossierOperation $operation, string $demandId): ?string
    {
        return $operation->dossier?->comments()->where('changed_fields->global_plus_demand_id', $demandId)
            ->first(['changed_fields'])?->changed_fields['global_plus_reference'] ?? null;
    }
}
