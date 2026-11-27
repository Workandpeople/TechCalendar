<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Mymar\MymarDocuments;
use App\Services\Tech\MymarOnSiteReports;
use Cofrac2\Deploy\Mymar\MymarDocumentFailure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class MobileMarController extends Controller
{
    public function show(Request $request, int $rdv, MymarDocuments $documents): JsonResponse
    {
        try {
            $catalogue = $documents->catalogue($request->user(), $rdv);
        } catch (\Throwable $error) {
            if ($error instanceof HttpExceptionInterface) {
                throw $error;
            }
            if ($error instanceof MymarDocumentFailure && in_array($error->httpStatus, [403, 404], true)) {
                abort($error->httpStatus);
            }
            abort(503, 'Les documents MAR sont momentanement indisponibles.');
        }

        return response()->json(['documents' => collect($catalogue['documents'])->map(fn (array $file) => [
            'id' => 'mar:'.$file['id'], 'name' => $file['name'], 'scope' => 'Travaux MAR', 'comment' => null,
            'is_private' => true, 'is_delegataire' => false,
            'url' => route('api.mobile.mar.documents.download', [$rdv, $file['id']]),
        ])->values(), 'can_upload_document' => false]);
    }

    public function reportContext(Request $request, int $rdv, MymarOnSiteReports $reports): JsonResponse
    {
        try {
            $page = $reports->page($request->user(), $rdv);
        } catch (RuntimeException $error) {
            if ($error instanceof HttpExceptionInterface) {
                throw $error;
            }
            abort(503, 'Ce rendez-vous MAR ne peut pas etre verifie. Contacte le planning.');
        }

        return response()->json(['snapshot' => $page['snapshot'], 'can_report' => $page['incident'] === null,
            'request_id' => (string) Str::uuid()]);
    }
}
