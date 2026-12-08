<?php

namespace App\Http\Controllers\Planner;

use App\Http\Controllers\Controller;
use App\Models\MymarFollowUpNote;
use App\Services\Mymar\MymarPendingBookings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class MymarFollowUpController extends Controller
{
    public function index(Request $request, int $dossier, MymarPendingBookings $pending): JsonResponse
    {
        $this->authorizeDossier($request, $dossier, $pending);
        $notes = MymarFollowUpNote::query()->where('source_dossier_id', $dossier)->with('author:id,first_name,last_name')
            ->latest('id')->limit(30)->get()->map(fn (MymarFollowUpNote $note): array => [
                'body' => $note->body, 'author' => $note->author?->full_name, 'created_at' => $note->created_at->toIso8601String(),
            ]);

        return response()->json(['notes' => $notes])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $dossier, MymarPendingBookings $pending): JsonResponse
    {
        $this->authorizeDossier($request, $dossier, $pending, fresh: true);
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:2000']]);
        MymarFollowUpNote::create(['source_dossier_id' => $dossier, 'author_id' => $request->user()->id, 'body' => trim($data['body'])]);

        return response()->json(['message' => 'Commentaire interne enregistré dans TechCalendar. Le statut MYMAR n’a pas changé.'], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    private function authorizeDossier(Request $request, int $dossier, MymarPendingBookings $pending, bool $fresh = false): void
    {
        $actor = $request->user();
        abort_unless(config('crm.v2_enabled') && $actor && ! $actor->trashed() && ! $actor->isExternal()
            && ($actor->admin || in_array($actor->role, [0, 1], true)), 403);
        abort_if($dossier < 1, 404);
        try {
            $item = $pending->find($dossier, $fresh);
        } catch (RuntimeException $exception) {
            if ($exception instanceof HttpExceptionInterface) {
                throw $exception;
            }
            abort(503, 'Lecture MYMAR indisponible. Réessayez après avoir actualisé la liste.');
        }
        abort_unless($item !== null, 404, 'Cette demande MAR après travaux n’est plus à placer.');
    }
}
