<?php

namespace App\Services;

use App\Models\MobileAccessToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CompleteFirstPassword
{
    public function change(User $user, string $password, ?MobileAccessToken $currentToken = null): void
    {
        $newHash = Hash::make($password);
        DB::transaction(function () use ($user, $newHash, $currentToken): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            abort_unless($locked->must_change_password && $locked->getAuthPassword() === $user->getAuthPassword(), 403);

            $locked->forceFill([
                'password' => $newHash,
                'must_change_password' => false,
                'remember_token' => null,
            ])->save();
            MobileAccessToken::query()->where('user_id', $user->id)
                ->when($currentToken !== null, fn ($tokens) => $tokens->whereKeyNot($currentToken->getKey()))->delete();
        });
        $user->refresh();
    }
}
