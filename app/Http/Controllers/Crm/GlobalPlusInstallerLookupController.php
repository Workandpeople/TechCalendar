<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Services\GlobalPlus\GlobalPlusApiException;
use App\Services\GlobalPlus\GlobalPlusInstallerLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class GlobalPlusInstallerLookupController extends Controller
{
    public function __invoke(Request $request, GlobalPlusInstallerLookup $lookup): JsonResponse
    {
        $data = $request->validate(['siren' => ['required', 'string', 'regex:/\A[0-9]{9}\z/']]);
        try {
            return response()->json($lookup->find($data['siren']))->header('Cache-Control', 'private, no-store');
        } catch (GlobalPlusApiException) {
            return response()->json(['message' => 'Catalogue Global+ indisponible. Rechargez la liste ou saisissez les coordonnées.'], 502);
        } catch (RuntimeException $error) {
            if ($error::class !== RuntimeException::class) {
                throw $error;
            }

            return response()->json(['message' => $error->getMessage()], 503);
        }
    }
}
