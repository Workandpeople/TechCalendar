<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use App\Models\DossierOperation;
use App\Services\GlobalPlus\DossierGlobalPlus;
use App\Services\GlobalPlus\GlobalPlusApiException;
use App\Services\GlobalPlus\GlobalPlusAppointmentService;
use App\Services\GlobalPlus\GlobalPlusDossierReference;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use RuntimeException;

final class DossierGlobalPlusController extends Controller
{
    public function __construct(private DossierGlobalPlus $exports, private GlobalPlusAppointmentService $lots) {}

    public function show(Dossier $dossier, DossierOperation $operation): JsonResponse
    {
        return $this->respond($dossier, $operation, fn ($row) => $this->exports->view($operation, $row));
    }

    public function references(Dossier $dossier, DossierOperation $operation): JsonResponse
    {
        return $this->respond($dossier, $operation, fn ($row) => $this->exports->references($operation, $row));
    }

    public function store(Request $request, Dossier $dossier, DossierOperation $operation): JsonResponse
    {
        return $this->respond($dossier, $operation, function ($row) use ($request, $operation): array {
            $current = $this->exports->view($operation, $row);
            $create = blank($current['demand_id']);
            $choices = $request->validate([
                'version_formulaire_id' => [Rule::requiredIf($create), 'nullable', 'integer', 'min:1'],
                'client_address_id' => [Rule::requiredIf($create), 'nullable', 'integer', 'min:1'],
                'controller_id' => ['required', 'integer', 'min:1'],
                'client_delegataire_confirmed' => ['sometimes', 'boolean'],
                'installer_address_id' => ['nullable', 'integer', 'min:1'],
                'installer_name' => ['nullable', 'string', 'max:255'],
                'installer_siren' => ['nullable', 'string', 'max:20'],
                'installer_phone' => ['nullable', 'string', 'max:40'],
                'installer_address' => ['nullable', 'string', 'max:255'],
                'installer_postal_code' => ['nullable', 'string', 'max:20'],
                'installer_city' => ['nullable', 'string', 'max:120'],
                'precariousness' => ['nullable', 'integer', 'min:0', 'max:10'],
                'title' => ['nullable', 'string', 'max:50'],
                'sub_title' => ['nullable', 'string', 'max:255'],
                'send_documents' => ['sometimes', 'boolean'],
            ]);
            if (! $current['can_send']) {
                throw new RuntimeException('Ce dossier ne peut pas être envoyé dans son état actuel.');
            }
            if ($row) {
                $row = $this->lots->queueDemand($row, $choices + ['send_documents' => false], $request->user());
            } else {
                $this->exports->queue($operation, $request->user(), $choices);
            }

            return $this->exports->view($operation->refresh(), $row);
        }, 202);
    }

    public function documents(Request $request, Dossier $dossier, DossierOperation $operation): JsonResponse
    {
        return $this->respond($dossier, $operation, function ($row) use ($request, $operation): array {
            if (! $this->exports->view($operation, $row)['can_sync']) {
                throw new RuntimeException('Ce dossier ne peut pas synchroniser ses documents.');
            }
            if ($row) {
                $row = $this->lots->syncDocuments($row);
            } else {
                $this->exports->queue($operation, $request->user(), [], documentsOnly: true);
            }

            return $this->exports->view($operation->refresh(), $row);
        });
    }

    public function reference(Request $request, Dossier $dossier, DossierOperation $operation): JsonResponse
    {
        return $this->respond($dossier, $operation, function ($row) use ($request, $operation): array {
            $current = $this->exports->view($operation, $row);
            if (blank($current['demand_id']) || filled($current['reference']) || $current['pending']) {
                throw new RuntimeException('Le numéro n’est pas à compléter pour cette fiche.');
            }
            $attributes = $request->validate(['number' => ['required', 'string', 'max:26', 'regex:'.GlobalPlusDossierReference::FORMAT]]);
            $number = GlobalPlusDossierReference::extract(['numero' => $attributes['number']]);
            GlobalPlusDossierReference::record($operation, $number, $current['demand_id'], $request->user()->id);

            return $this->exports->view($operation, $row);
        });
    }

    public function recoverReference(Request $request, Dossier $dossier, DossierOperation $operation): JsonResponse
    {
        return $this->respond($dossier, $operation, fn ($row) => $this->exports->recoverReference($operation, $row, $request->user()));
    }

    private function respond(Dossier $dossier, DossierOperation $operation, Closure $action, int $status = 200): JsonResponse
    {
        Gate::authorize('update', $dossier);
        abort_unless($operation->dossier_id === $dossier->id, 404);
        try {
            $row = $this->exports->lotRow($operation);
            if ($row && (in_array(data_get($operation->global_plus_export, 'status'), ['creation_pending', 'creation_uncertain', 'appointment_pending', 'documents_pending'], true)
                || filled(data_get($operation->global_plus_export, 'demand_id')))) {
                throw new RuntimeException('Un envoi hors lot existe déjà. Vérifiez le dossier dans Global+ avant toute nouvelle action.');
            }

            return response()->json($action($row), $status)->header('Cache-Control', 'private, no-store');
        } catch (GlobalPlusApiException $error) {
            return response()->json(['message' => $error->getMessage()], 502);
        } catch (RuntimeException $error) {
            if ($error::class !== RuntimeException::class) {
                throw $error;
            }

            return response()->json(['message' => $error->getMessage()], 422);
        }
    }
}
