<?php

namespace App\Services\Mobile;

use App\Models\Appointment;
use App\Models\Dossier;
use App\Models\DossierDocument;
use App\Models\User;
use App\Services\Tech\OnSiteVisitContext;
use App\Services\Tech\TechnicianDocuments;
use App\Services\Tech\TechnicianOnSiteReports;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class MobileAppointmentWorkspace
{
    public function __construct(private readonly TechnicianDocuments $documents) {}

    public function details(User $actor, Appointment $appointment): array
    {
        Gate::forUser($actor)->authorize('view', $appointment);
        $page = $this->documents->page($actor, $appointment, downloadRoute: 'api.mobile.documents.download');
        $files = [];
        foreach ($page['documentGroups'] as $scope => $group) {
            foreach ($group?->items() ?? [] as $file) {
                $files[] = [
                    'id' => $scope.':'.$file['id'], 'name' => $file['name'], 'scope' => $scope,
                    'outcome' => $file['outcome'] ?? null,
                    'comment' => $file['description'] ?? null, 'url' => $file['url'],
                    'is_private' => true, 'is_delegataire' => false,
                ];
            }
        }
        $groups = collect($page['documentGroups'])->filter();
        $nextPage = (int) $groups->max(fn ($group) => $group->currentPage()) + 1;

        return [
            'documents' => $files, 'document_count' => $page['documentCount'],
            'next_document_path' => $groups->contains(fn ($group) => $group->hasMorePages())
                ? '/mobile/appointments/'.$appointment->id.'/details?documents_page='.$nextPage.'&archive_page='.$nextPage.'&lot_documents_page='.$nextPage : null,
            'can_upload_document' => $appointment->dossierOperation?->dossier !== null,
            'can_report' => Gate::forUser($actor)->allows('reportOnSiteProblem', $appointment),
            'snapshot' => app(TechnicianOnSiteReports::class)->snapshot($appointment),
            ...app(OnSiteVisitContext::class)->issue($appointment),
        ];
    }

    public function upload(User $actor, Appointment $appointment, UploadedFile $file, string $name, ?string $comment): array
    {
        Gate::forUser($actor)->authorize('view', $appointment);
        $appointment->loadMissing('dossierOperation.dossier');
        $dossierId = $appointment->dossierOperation?->dossier?->id;
        abort_unless($dossierId, 422, 'Ce rendez-vous ne dispose pas de dossier natif.');
        $path = $file->store('crm/dossiers/'.$dossierId, 'local');
        if (! is_string($path)) {
            throw new RuntimeException('Le document ne peut pas etre enregistre.');
        }
        try {
            $document = DB::transaction(function () use ($actor, $appointment, $dossierId, $file, $path, $name, $comment): DossierDocument {
                $dossier = Dossier::query()->lockForUpdate()->findOrFail($dossierId);
                $dossier->operations()->lockForUpdate()->findOrFail($appointment->dossier_operation_id);
                $locked = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
                Gate::forUser($actor->fresh())->authorize('view', $locked);
                abort_unless($locked->dossier_operation_id === $appointment->dossier_operation_id, 409);
                $document = $dossier->documents()->create([
                    'author_id' => $actor->id, 'dossier_operation_id' => $locked->dossier_operation_id,
                    'name' => $name, 'description' => $comment, 'document_type' => 'free',
                    'path' => $path, 'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
                    'client_visible' => false, 'delegataire_visible' => false,
                ]);
                $dossier->activities()->create(['author_id' => $actor->id, 'kind' => 'document', 'body' => 'Document ajoute depuis le mobile : '.$name]);

                return $document;
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

        return ['id' => 'Documents du dossier:'.$document->id, 'name' => $document->name, 'scope' => 'Documents du dossier',
            'comment' => $document->description, 'is_private' => true, 'is_delegataire' => false,
            'url' => route('api.mobile.documents.download', [$appointment, 'dossier', $document->id])];
    }
}
