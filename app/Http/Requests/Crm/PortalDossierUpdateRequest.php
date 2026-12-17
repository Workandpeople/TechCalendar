<?php

namespace App\Http\Requests\Crm;

use App\Services\Crm\ClientAccess;
use App\Services\Crm\DossierInternalReference;
use Illuminate\Foundation\Http\FormRequest;

final class PortalDossierUpdateRequest extends FormRequest
{
    public function authorize(ClientAccess $access): bool
    {
        return $access->allows($this->user(), 'edit_dossiers') && $access->viewDossier($this->user(), $this->route('dossier'));
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'company_name' => ['nullable', 'required_without:last_name', 'string', 'max:190'],
            'first_name' => ['nullable', 'string', 'max:120'],
            'last_name' => ['nullable', 'required_without:company_name', 'string', 'max:120'],
            'legacy_reference' => ['sometimes', 'nullable', 'string', 'max:255', 'not_regex:/[\x00-\x1F\x7F]/',
                'not_regex:'.DossierInternalReference::GENERATED_PATTERN],
        ];
    }

    public function messages(): array
    {
        return [
            'company_name.required_without' => 'Indiquez la raison sociale ou le nom du bénéficiaire.',
            'last_name.required_without' => 'Indiquez la raison sociale ou le nom du bénéficiaire.',
            'legacy_reference.not_regex' => 'Utilisez la référence interne du dossier, pas un identifiant généré par le CRM.',
        ];
    }
}
