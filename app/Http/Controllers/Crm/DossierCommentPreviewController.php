<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class DossierCommentPreviewController extends Controller
{
    public function __invoke(Dossier $dossier): JsonResponse
    {
        Gate::authorize('view', $dossier);

        $dossier->loadCount('comments')->load(['comments' => fn ($query) => $query->withAuthorLabel()
            ->orderByDesc('created_at')->orderByDesc('id')->limit(3)]);

        return response()->json(['preview' => view('crm.dossiers.comments-preview', compact('dossier'))->render()])
            ->header('Cache-Control', 'private, no-store');
    }
}
