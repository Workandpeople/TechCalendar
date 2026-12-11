<?php

namespace App\Services;

use App\Mail\UserCreatedCredentialsMail;
use App\Models\User;
use App\Rules\NewInternalAccountPassword;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class InternalUserProvisioning
{
    public static function temporaryPasswordRules(): array
    {
        return ['bail', 'nullable', 'string', new NewInternalAccountPassword, Password::defaults()];
    }

    public function create(array $attributes, ?string $temporaryPassword, Closure $syncRelations): bool
    {
        $plainPassword = $temporaryPassword ?? Str::password(16);
        $user = DB::transaction(function () use ($attributes, $plainPassword, $syncRelations): User {
            $user = User::query()->internal()->create([
                ...$attributes,
                'password' => Hash::make($plainPassword),
                'must_change_password' => true,
            ]);
            $syncRelations($user);

            return $user;
        });

        if ($temporaryPassword !== null) {
            return false;
        }

        Mail::to($user->email)->send(new UserCreatedCredentialsMail($user, $plainPassword));

        return true;
    }
}
