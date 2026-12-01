<?php

namespace App\Services\Crm;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class DossierMailLimit
{
    public const NAME = 'dossier-mail-send';

    public static function register(): void
    {
        RateLimiter::for(self::NAME, fn (Request $request) => Limit::perMinute(10)
            ->by((string) $request->user()->getAuthIdentifier())
            ->response(self::rejected(...)));
    }

    private static function rejected(Request $request, array $headers): JsonResponse|RedirectResponse
    {
        $wait = max(1, (int) ($headers['Retry-After'] ?? 60));
        $message = "Limite d’envoi atteinte. Aucun e-mail n’a été envoyé pour cette demande. Réessayez dans $wait s.";

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'retry_after' => $wait], 429, $headers);
        }

        $draft = ['_form' => 'mail'];
        foreach (['recipient_email' => 190, 'mail_template_id' => 20, 'subject' => 190, 'markdown_body' => 60000] as $key => $max) {
            $value = $request->input($key);
            if (is_string($value)) {
                $draft[$key] = mb_substr($value, 0, $max);
            }
        }

        return redirect(route('v2.dossiers.show', $request->route('dossier')).'#envoyer-email', 303)
            ->with('dossier_mail_rate_limit', $message)->withInput($draft);
    }
}
