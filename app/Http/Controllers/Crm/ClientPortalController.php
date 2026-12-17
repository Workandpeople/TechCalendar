<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\ClientCorrectionRequest;
use App\Http\Requests\Crm\ClientDossierListRequest;
use App\Http\Requests\Crm\ClientDossierRequest;
use App\Http\Requests\Crm\PortalDossierUpdateRequest;
use App\Http\Responses\DocumentUploadResponse;
use App\Models\Dossier;
use App\Models\DossierDocument;
use App\Models\DossierOperation;
use App\Models\ExternalDelegataire;
use App\Models\Service;
use App\Services\Crm\ClientAccess;
use App\Services\Crm\ClientPortal;
use App\Services\Crm\CollectedDossierDocuments;
use App\Services\Crm\DossierLinkedDocuments;
use App\Services\Crm\DossierRegistry;
use App\Services\Crm\PortalDossierProcessing;
use App\Services\Crm\PortalLotOverview;
use App\Services\Crm\PostVisitWorkflow;
use App\Services\DocumentUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ClientPortalController extends Controller
{
    public function index(ClientDossierListRequest $request, ClientPortal $portal)
    {
        return view('client.dossiers', $portal->dossiers($request->user(), $request->validated()));
    }

    public function show(Request $request, Dossier $dossier, ClientPortal $portal)
    {
        return view('client.dossier', $portal->dossier($request->user(), $dossier));
    }

    public function update(PortalDossierUpdateRequest $request, Dossier $dossier, ClientPortal $portal)
    {
        $portal->correct($request->user(), $dossier, $request->validated());

        return redirect()->route('client.dossiers.show', $dossier)->with('status', 'Les corrections ont été enregistrées.');
    }

    public function create()
    {
        Gate::authorize('createFromPortal', Dossier::class);

        return view('client.create-dossier', [
            'dossier' => new Dossier,
            'submissionId' => (string) Str::uuid(),
            'services' => Service::query()->catalog()->orderBy('name')->get(['id', 'name', 'type']),
            'portalDelegataires' => ExternalDelegataire::query()->active()->where('kind', 'delegataire')->orderBy('name')->get(['id', 'name', 'company_name']),
        ]);
    }

    public function store(ClientDossierRequest $request, DossierRegistry $registry)
    {
        $dossier = $registry->createForClient($request->user(), $request->validated());

        return redirect()->route('client.dossiers.show', $dossier)
            ->with('status', 'Dossier créé. Notre équipe le retrouve dans « Prise de RDV » pour organiser la visite.');
    }

    public function lots(Request $request, ClientAccess $access, PortalLotOverview $overview)
    {
        $actor = $request->user();
        $lots = $access->lots($actor)->withCount(['appointments' => fn ($rows) => $access->lotRows($rows, $actor)])->latest('id')->paginate(12);
        $showProgress = $actor->externalClient->kind === 'delegataire';

        return view('client.lots', ['lots' => $lots, 'showProgress' => $showProgress,
            'progress' => $showProgress ? $overview->statistics($actor, $lots->getCollection()) : []]);
    }

    public function lot(Request $request, int $lot, ClientPortal $portal)
    {
        $filters = $request->validate(['professional' => ['nullable', 'string', 'max:190']]);

        return view('client.lot', $portal->lot($request->user(), $lot, $filters['professional'] ?? null));
    }

    public function markProcessing(Request $request, Dossier $dossier, PortalDossierProcessing $processing)
    {
        $data = $request->validate(['processed' => ['required', 'boolean']]);
        $processed = (bool) $data['processed'];
        $processing->mark($request->user(), $dossier, $processed);

        return $request->expectsJson()
            ? response()->json(['processed' => $processed])
            : back()->with('status', $processed ? 'Dossier marqué comme traité.' : 'Dossier remis à traiter.');
    }

    public function comment(Request $request, Dossier $dossier, DossierRegistry $registry)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:10000']]);
        $registry->addComment($request->user(), $dossier, $data['body']);

        return redirect()->route('client.dossiers.show', $dossier)->with('status', 'Commentaire transmis à notre équipe.');
    }

    public function upload(Request $request, Dossier $dossier, DossierRegistry $registry)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:190'],
            'document' => ['bail', 'required', 'file', DocumentUpload::SIZE_RULE, 'mimes:pdf,jpg,jpeg,png,webp,docx,xlsx', 'extensions:pdf,jpg,jpeg,png,webp,docx,xlsx']],
            ['document.max' => DocumentUpload::TOO_LARGE]);
        $registry->addDocument($request->user(), $dossier, $data['document'], $data['name']);

        return new DocumentUploadResponse(route('client.dossiers.show', $dossier).'#client-documents', 'Document transmis à notre équipe.');
    }

    public function download(Request $request, DossierDocument $document, DossierRegistry $registry)
    {
        return $registry->download($request->user(), $document, $request->boolean('preview'));
    }

    public function removeDocument(Request $request, DossierDocument $document, DossierRegistry $registry)
    {
        $registry->removeClientDocument($request->user(), $document);

        return redirect()->to(route('client.dossiers.show', $document->dossier_id).'#client-documents')
            ->with('status', 'Votre document a été supprimé du dossier.');
    }

    public function respondToNonConformity(ClientCorrectionRequest $request, Dossier $dossier, DossierOperation $operation, PostVisitWorkflow $workflow)
    {
        $workflow->respond($request->user(), $dossier, $operation, $request->validated());

        $visible = app(ClientAccess::class)->viewDossier($request->user(), $dossier);

        return new DocumentUploadResponse(route($visible ? 'client.dossiers.show' : 'client.dossiers', $visible ? [$dossier] : []),
            'Votre réponse a été transmise. La prestation est maintenant en recontrôle auprès de notre équipe.');
    }

    public function archive(Request $request, Dossier $dossier, int $document, CollectedDossierDocuments $documents)
    {
        return $documents->download($request->user(), $dossier, $document, $request->boolean('preview'));
    }

    public function lotDocument(Request $request, Dossier $dossier, int $document, DossierLinkedDocuments $documents)
    {
        return $documents->download($request->user(), $dossier, $document, $request->boolean('preview'));
    }
}
