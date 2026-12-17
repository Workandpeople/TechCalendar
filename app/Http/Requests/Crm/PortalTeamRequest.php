<?php

namespace App\Http\Requests\Crm;

use App\Services\Crm\ClientAccess;
use App\Services\Crm\PortalTeam;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class PortalTeamRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    public function authorize(ClientAccess $access): bool
    {
        return $access->allows($this->user(), 'manage_team');
    }

    public function rules(PortalTeam $team): array
    {
        $options = $team->options($this->user());
        $creating = $this->route('member') === null;

        return [
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['required', 'string', 'max:120'],
            'email' => $creating ? ['bail', 'required', 'string', 'email:rfc', 'max:190', Rule::unique('users')] : ['prohibited'],
            'password' => [$creating ? 'required' : 'nullable', 'string', 'confirmed', Password::min(12), 'max:72'],
            'portal_enabled' => ['required', 'boolean'],
            'permissions' => ['sometimes', 'array:'.implode(',', array_keys($options['permissions']))],
            'permissions.*' => ['boolean'],
            'categories' => [Rule::requiredIf($this->boolean('portal_enabled')), 'array', 'list', 'max:'.count($options['categories'])],
            'categories.*' => ['string', 'distinct', Rule::in(array_keys($options['categories']))],
            'role' => ['prohibited'], 'admin' => ['prohibited'], 'external_client_id' => ['prohibited'],
            'portal_parent_id' => ['prohibited'], 'portal_permissions' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'categories.required' => 'Choisissez au moins une catégorie pour activer cet accès.',
            'email.unique' => 'Cette adresse ne peut pas être utilisée.',
            'password.confirmed' => 'La confirmation du mot de passe ne correspond pas.',
            'password.min' => 'Le mot de passe temporaire doit comporter au moins 12 caractères.',
        ];
    }
}
