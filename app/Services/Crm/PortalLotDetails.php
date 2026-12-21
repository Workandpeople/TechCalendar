<?php

namespace App\Services\Crm;

use App\Models\Appointment;
use App\Models\DossierDocument;
use App\Models\DossierOperation;
use App\Models\LotAppointment;
use App\Models\User;
use App\Support\ReportOutcome;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PortalLotDetails
{
    public function __construct(private ClientAccess $access, private PortalLotAppointmentRequests $requests,
        private CollectedDossierDocuments $collected) {}

    public function forRows(User $actor, Collection $rows): array
    {
        $operations = $rows->mapWithKeys(function (LotAppointment $row): array {
            $placed = $row->appointment?->dossierOperation;
            $prepared = $row->crmOperation;

            return [$row->id => $placed && $prepared && ! $placed->is($prepared) ? null : ($placed ?? $prepared)];
        })->filter();
        $dossierIds = $operations->pluck('dossier_id')->unique();
        if ($dossierIds->isEmpty()) {
            return [];
        }
        $allowed = $this->access->dossiers($actor)->whereKey($dossierIds->all())->select('dossiers.id')->withCount('operations')->get()->keyBy('id');
        $operations = $operations->filter(fn (DossierOperation $operation): bool => $allowed->has($operation->dossier_id));
        $outcomesOnly = $actor->externalClient->kind === 'client';
        $reports = $this->access->allows($actor, 'view_reports') ? $this->reports($actor, $operations, $allowed, $outcomesOnly) : [];

        return $rows->mapWithKeys(function (LotAppointment $row) use ($operations, $reports, $outcomesOnly): array {
            $operation = $operations->get($row->id);
            if (! $operation) {
                return [];
            }
            $appointment = $row->appointment;
            $report = $reports[$operation->id] ?? null;
            if ($outcomesOnly) {
                return [$row->id => ['report' => $report]];
            }

            return [$row->id => [
                'appointment' => $appointment?->status === Appointment::STATUS_SCHEDULED ? $appointment : null,
                'can_cancel' => $this->requests->canRequestCancellation($row),
                'status' => DossierStatusCatalog::describe($operation->legacy_status)['label'],
                'inspected_on' => $operation->inspected_on?->format('d/m/Y') ?? ($report['inspected_on'] ?? null),
                'report' => $report,
            ]];
        })->all();
    }

    /** Only return conclusions for reports shared with this organisation, never a private result. */
    public function listingOutcomes(User $actor, Collection $page): array
    {
        if (! $this->access->allows($actor, 'view_reports')) {
            return [];
        }

        $operations = $page->flatMap->operations;
        if ($operations->isEmpty()) {
            return [];
        }

        return array_map(fn ($report) => $report['outcome'], $this->reports($actor, $operations, $page->keyBy('id'), true));
    }

    private function reports(User $actor, Collection $operations, Collection $dossiers, bool $outcomesOnly = false): array
    {
        $query = DossierDocument::query()->select(['id', 'dossier_id', 'dossier_operation_id', 'document_type', 'control_outcome', 'inspected_on'])
            ->where($this->access->audienceColumn($actor), true)
            ->where('document_type', 'report')->where('mime_type', 'application/pdf');
        $reportIds = $operations->pluck('report_document_id')->filter()->unique()->values();
        $pointed = $reportIds->isEmpty() ? collect() : (clone $query)->whereKey($reportIds->all())->get()->keyBy('id');
        $unpointed = $operations->whereNull('report_document_id');
        $byOperation = $unpointed->isEmpty() ? collect() : (clone $query)->whereIn('dossier_operation_id', $unpointed->pluck('id'))
            ->latest('id')->groupLimit(1, 'dossier_operation_id')->get()->keyBy('dossier_operation_id');
        $archiveDossiers = $unpointed->reject(fn (DossierOperation $operation) => $byOperation->has($operation->id))
            ->filter(function (DossierOperation $operation) use ($dossiers): bool {
                $dossier = $dossiers[$operation->dossier_id];

                return (int) ($dossier->operations_count ?? $dossier->operations->count()) === 1;
            })->pluck('dossier_id')->unique();
        $archives = $archiveDossiers->isEmpty() ? collect() : $this->access->filterLegacyDocuments(DB::table('legacy_records')
            ->where('source_table', 'dossier_document')->whereIn('dossier_id', $archiveDossiers)
            ->where(fn ($query) => $query->where('payload->document_type', 'report')
                ->orWhere(fn ($query) => $query->whereNotNull('payload->reference_controle')->where('payload->reference_controle', '<>', ''))), $actor)
            ->orderByDesc('source_id')->groupLimit(1, 'dossier_id')
            ->get($outcomesOnly ? ['dossier_id', 'payload'] : ['*'])->keyBy('dossier_id');

        return $operations->mapWithKeys(function (DossierOperation $operation) use ($actor, $pointed, $byOperation, $archives, $dossiers, $outcomesOnly): array {
            $document = $operation->report_document_id ? $pointed->get($operation->report_document_id) : $byOperation->get($operation->id);
            if ($document && (int) $document->dossier_id === (int) $operation->dossier_id
                && ($document->dossier_operation_id === null || (int) $document->dossier_operation_id === (int) $operation->id)) {
                $outcome = $document->reportOutcome([$operation]);
                if ($outcomesOnly) {
                    return [$operation->id => ['outcome' => $outcome]];
                }

                return [$operation->id => ['url' => route('client.documents.download', [$document, 'preview' => 1]),
                    'outcome' => $outcome,
                    'inspected_on' => $document->inspected_on?->format('d/m/Y')]];
            }
            $record = $archives->get($operation->dossier_id);
            if (! $operation->report_document_id && $record) {
                $source = json_decode($record->payload, true) ?: [];
                $outcome = ReportOutcome::fromArchive($source);
                if ($outcomesOnly) {
                    return [$operation->id => ['outcome' => $outcome]];
                }
                if ($this->collected->reportFile($actor, $dossiers[$operation->dossier_id], $record) !== null) {
                    $date = is_string($source['date_rdv'] ?? null) ? substr($source['date_rdv'], 0, 10) : '';
                    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

                    return [$operation->id => ['url' => route('client.dossiers.archive', [$operation->dossier_id, $record->source_id, 'preview' => 1]),
                        'outcome' => $outcome,
                        'inspected_on' => $parsed && $parsed->format('Y-m-d') === $date ? $parsed->format('d/m/Y') : null]];
                }
            }

            return [];
        })->all();
    }
}
