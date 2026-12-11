<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Rules\NewInternalAccountPassword;
use App\Services\CompleteFirstPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

class FirstLoginPasswordController extends Controller
{
    public function update(Request $request, CompleteFirstPassword $passwords): RedirectResponse
    {
        $user = $request->user();

        abort_unless((bool) $user, 403);

        if (! $user->must_change_password) {
            return back();
        }

        $validated = $request->validate([
            'password' => ['bail', 'required', 'confirmed', Password::defaults(), new NewInternalAccountPassword($user)],
        ]);

        $passwords->change($user, $validated['password']);
        $request->session()->forget('internal_first_password_pending');
        $request->session()->regenerate(true);

        return redirect()->route($user->isExternal() ? 'client.dossiers' : 'dashboard')
            ->with('status', 'Mot de passe mis à jour.');
    }
}
