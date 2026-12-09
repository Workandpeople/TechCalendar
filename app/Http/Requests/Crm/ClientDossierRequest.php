<?php

namespace App\Http\Requests\Crm;

use App\Models\Dossier;
use App\Services\Crm\DossierDuplicateCheck;
use Closure;
use Illuminate\Validation\Rule;

class ClientDossierRequest extends DossierRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('createFromPortal', Dossier::class) ?? false;
    }

    public function rules(): array
    {
        $rules = parent::rules();
        foreach (array_keys($rules) as $field) {
            if (in_array($field, ['reference', 'client_id', 'delegataire_id', 'version', 'legacy_lot_name', 'legacy_reference'], true)
                || str_starts_with($field, 'client_contact') || str_starts_with($field, 'delegataire_contact')) {
                unset($rules[$field]);
            }
        }
        $rules['submission_id'] = ['required', 'uuid'];
        $rules['phone'] = ['bail', 'required', 'string', 'max:500', static function (string $attribute, string $value, Closure $fail): void {
            if (DossierDuplicateCheck::phones($value) === []) {
                $fail('Indiquez un numéro de téléphone ou le numéro de secours '.DossierDuplicateCheck::PLACEHOLDER_PHONE.'.');
            }
        }];
        $rules['portal_delegataire_id'] = ['nullable', 'integer', Rule::exists('external_delegataires', 'id')
            ->where('kind', 'delegataire')->where('is_active', true)];
        $rules['service_ids.*'] = ['required', 'integer', 'distinct', Rule::exists('services', 'id')->whereNull('retired_at')];

        return $rules;
    }

    public function attributes(): array
    {
        return [...parent::attributes(), 'submission_id' => 'identifiant de transmission'];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'phone.required' => 'Le numéro de téléphone du bénéficiaire est obligatoire.',
            'submission_id.uuid' => 'Le formulaire a expiré ou est invalide. Rechargez la page avant de réessayer.',
        ];
    }
}
