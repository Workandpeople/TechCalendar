<?php

namespace App\Http\Middleware;

use App\Models\MobileAccessToken;
use App\Services\Mobile\MobileReviewWorkspace;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMobileToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainToken = $request->bearerToken();

        if (! is_string($plainToken) || trim($plainToken) === '') {
            return $this->unauthorized();
        }

        $accessToken = MobileAccessToken::query()
            ->with('user')
            ->where('token_hash', hash('sha256', $plainToken))
            ->where(function ($query): void {
                $query
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->first();

        $user = $accessToken?->user;

        if (! $accessToken || ! $user || (int) $user->role !== 2 || (bool) $user->admin || $user->isExternal()) {
            return $this->unauthorized();
        }

        if (! $accessToken->last_used_at || $accessToken->last_used_at->lt(now()->subMinutes(5))) {
            $accessToken->forceFill(['last_used_at' => now()])->save();
        }

        $request->attributes->set('mobile_access_token', $accessToken);
        $request->setUserResolver(fn () => $user);
        Auth::setUser($user);

        if (app(MobileReviewWorkspace::class)->allows($user)
            && ! $request->routeIs('api.mobile.review.*', 'api.mobile.me', 'api.mobile.planning', 'api.mobile.logout', 'api.mobile.preferences.update', 'api.mobile.first-password.update')) {
            return response()->json(['message' => 'Ce compte de demonstration ne peut pas acceder aux dossiers reels.'], 403);
        }

        if ($user->must_change_password && ! in_array($request->route()?->getName(), [
            'api.mobile.me', 'api.mobile.logout', 'api.mobile.first-password.update',
        ], true)) {
            return response()->json(['message' => 'Modifie ton mot de passe avant de consulter le planning.', 'code' => 'password_change_required'], 403);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json([
            'message' => 'Session mobile invalide ou expirée.',
        ], 401);
    }
}
