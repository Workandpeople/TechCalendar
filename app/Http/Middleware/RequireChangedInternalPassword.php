<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireChangedInternalPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $user->isExternal()) {
            return $next($request);
        }
        if (! $user->must_change_password) {
            if ($request->session()->get('internal_first_password_pending')) {
                Auth::guard('web')->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return $request->expectsJson() ? response()->json(['message' => __('auth.failed')], 401) : redirect()->route('login');
            }

            return $next($request);
        }
        if ($request->session()->has(Auth::guard('web')->getName())) {
            $request->session()->put('internal_first_password_pending', true);
        }
        if ($request->routeIs('profile', 'login', 'logout', 'account.first-password.update', 'dashboard', 'planner.dashboard')) {
            // Both dashboards already handle first-login redirects and preserve their own role checks.
            return $next($request);
        }

        $isOwnDashboard = ($request->routeIs('admin.dashboard') && $user->admin)
            || ($request->routeIs('manager.dashboard') && $user->role === 0)
            || ($request->routeIs('tech.planning') && $user->role === 2);
        if ($isOwnDashboard && ! $request->expectsJson()) {
            return redirect()->route('profile');
        }

        abort(403, 'Changez le mot de passe temporaire avant de continuer.');
    }
}
