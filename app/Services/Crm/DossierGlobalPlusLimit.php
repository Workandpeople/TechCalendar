<?php

namespace App\Services\Crm;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class DossierGlobalPlusLimit
{
    public const STATUS = 'dossier-global-plus-status';

    public const REFERENCES = 'dossier-global-plus-references';

    public const SEND = 'dossier-global-plus-send';

    public const DOCUMENTS = 'dossier-global-plus-documents';

    public const NUMBER = 'dossier-global-plus-number';

    public static function register(): void
    {
        foreach ([
            self::STATUS => 60,
            self::REFERENCES => 15,
            self::SEND => 10,
            self::DOCUMENTS => 6,
            self::NUMBER => 10,
        ] as $name => $attempts) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($attempts)
                ->by((string) $request->user()->getAuthIdentifier())
                ->response(self::rejected(...)));
        }
    }

    private static function rejected(Request $request, array $headers): JsonResponse
    {
        $wait = max(1, (int) ($headers['Retry-After'] ?? 60));
        $message = $request->isMethodSafe()
            ? "Trop de consultations Global+. Réessayez dans $wait s."
            : "Limite de requêtes Global+ atteinte. Cette action n’a pas été exécutée. Réessayez dans $wait s.";

        return response()->json(['message' => $message, 'retry_after' => $wait], 429, $headers + ['Cache-Control' => 'no-store']);
    }
}
