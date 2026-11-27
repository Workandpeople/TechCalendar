<?php

namespace App\Console\Commands;

use App\Models\Dossier;
use App\Models\Lot;
use App\Models\LotAppointment;
use App\Services\Crm\LotDossiers;
use Illuminate\Console\Command;

final class SyncLotDossiers extends Command
{
    protected $signature = 'lots:sync-dossiers {--apply : Creer les liens locaux manquants, sinon audit} {--after-id=0} {--limit=1000}';

    protected $description = 'Rapproche les lots physiques de la base CRM, sans envoi externe ni modification de rendez-vous.';

    public function handle(LotDossiers $linker): int
    {
        $after = filter_var($this->option('after-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if (! config('crm.v2_enabled') || $after === false || $limit === false || config('simulation.enabled')) {
            $this->error('V2 hors simulation, limite et curseur valides requis.');

            return self::FAILURE;
        }
        $rows = LotAppointment::query()->where('id', '>', $after)
            ->where(fn ($query) => $query->whereHas('lot', fn ($lot) => $lot->where('type', Lot::TYPE_FULL_CONTROL))->orWhereNotNull('appointment_id'))
            ->where(fn ($query) => $query->whereNotNull('service_id')
                ->orWhereHas('lot', fn ($lot) => $lot->whereNotNull('service_id'))
                ->orWhereHas('appointment', fn ($appt) => $appt->whereNotNull('service_id')))
            ->whereNull('dossier_operation_id')->with('appointment:id,dossier_operation_id')
            ->orderBy('id')->limit($limit)->get();
        $created = 0;
        $linked = 0;
        $skipped = 0;
        $unresolved = 0;
        foreach ($rows as $row) {
            if (Dossier::onlyTrashed()->where('source', 'lot')->where('source_reference', (string) $row->id)->exists()) {
                $skipped++;

                continue;
            }
            if ($this->option('apply')) {
                $existed = $row->appointment?->dossier_operation_id || Dossier::query()->where('source', 'lot')->where('source_reference', (string) $row->id)->exists();
                if ($operation = $linker->ensure($row)) {
                    $linked++;
                    $created += ! $existed && $operation->wasRecentlyCreated ? 1 : 0;
                } else {
                    $unresolved++;
                }
            }
        }
        $this->line(json_encode(['dry_run' => ! $this->option('apply'), 'examined' => $rows->count(),
            'created' => $created, 'linked' => $linked, 'skipped_deleted' => $skipped, 'next_after_id' => $rows->last()?->id ?? $after,
            'skipped_unresolved' => $unresolved,
            'batch_full' => $rows->count() === $limit, 'messages_sent' => false, 'external_requests' => false], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
