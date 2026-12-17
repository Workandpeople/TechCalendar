<?php

namespace App\Services\Crm;

use App\Models\Dossier;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final class PortalDossierProcessing
{
    public const FILTERS = ['pending' => 'À traiter', 'processed' => 'Traité'];

    public function __construct(private readonly ClientAccess $access) {}

    public function select(Builder $dossiers, User $actor): void
    {
        $dossiers->addSelect(['portal_processed_at' => $this->membership($actor)->select('processed_at')]);
    }

    public function filter(Builder $dossiers, User $actor, string $state): void
    {
        $membership = $this->membership($actor)->selectRaw('1');
        if ($state === 'processed') {
            $dossiers->whereExists($membership);
        } else {
            $dossiers->whereNotExists($membership);
        }
    }

    public function mark(User $actor, Dossier $dossier, bool $processed): void
    {
        abort_unless($this->access->allows($actor, 'process_dossiers') && $this->access->viewDossier($actor, $dossier), 403);
        $key = ['organisation_id' => $actor->external_client_id, 'dossier_id' => $dossier->id];

        if ($processed) {
            DB::table('portal_dossier_processing')->upsert(
                [$key + ['processed_at' => now()]], ['organisation_id', 'dossier_id'], ['processed_at'],
            );
        } else {
            DB::table('portal_dossier_processing')->where($key)->delete();
        }
    }

    private function membership(User $actor): QueryBuilder
    {
        return DB::table('portal_dossier_processing')->where('organisation_id', $actor->external_client_id)
            ->whereColumn('portal_dossier_processing.dossier_id', 'dossiers.id');
    }
}
