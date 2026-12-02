<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\ExternalDelegataire;
use App\Models\Service;
use App\Services\Crm\ClientAccess;
use App\Services\GlobalPlus\GlobalPlusApiException;
use App\Services\GlobalPlus\GlobalPlusCatalogMappings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class GlobalPlusCatalogMappingController extends Controller
{
    public function __construct(private readonly GlobalPlusCatalogMappings $mappings, private readonly ClientAccess $access) {}

    public function organisation(Request $request, ExternalDelegataire $client): JsonResponse
    {
        $this->access->manage($request->user());

        return $this->respond($request, $client);
    }

    public function service(Request $request, Service $service): JsonResponse
    {
        $this->access->manage($request->user());
        abort_if($service->retired_at !== null, 404);

        return $this->respond($request, $service);
    }

    private function respond(Request $request, ExternalDelegataire|Service $record): JsonResponse
    {
        try {
            if (! $request->isMethod('PUT')) {
                return response()->json($this->mappings->choices($record));
            }

            $data = $request->validate([
                'remote_id' => ['present', 'nullable', 'integer', 'min:1'],
                'scope' => ['required_with:remote_id', 'nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            ]);
            $mapping = $this->mappings->save($record, $data['remote_id'] === null ? null : (int) $data['remote_id'], $data['scope'] ?? null);

            return response()->json(['mapping' => $mapping]);
        } catch (GlobalPlusApiException|ConnectionException) {
            return response()->json(['message' => 'Référentiel Global+ indisponible. Réessaie dans quelques instants.'], 503);
        }
    }
}
