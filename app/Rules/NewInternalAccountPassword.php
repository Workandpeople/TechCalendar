<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Hash;

class NewInternalAccountPassword implements ValidationRule
{
    public function __construct(private readonly ?User $user = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || strlen($value) > 72 || str_contains($value, "\0")) {
            $fail('Le mot de passe doit tenir dans 72 octets et ne pas contenir de caractère nul.');
        } elseif ($this->user && Hash::check($value, $this->user->password)) {
            $fail('Choisissez un mot de passe différent du mot de passe temporaire.');
        }
    }
}
