<?php

namespace App\Http\Requests\Crm;

use App\Services\Crm\ClientAccess;
use App\Services\Crm\DossierStatusCatalog;
use App\Services\Crm\PortalDossierProcessing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClientDossierListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() && app(ClientAccess::class)->active($this->user())
            && ! $this->user()->must_change_password;
    }

    public function rules(): array
    {
        $services = $this->filled('service_ids')
            ? app(ClientAccess::class)->dossierServices($this->user())->pluck('services.id')->all() : [];
        $companies = $this->filled('company_ids')
            ? app(ClientAccess::class)->dossierCompanies($this->user())->pluck('external_delegataires.id')->all() : [];

        return [
            'q' => ['nullable', 'string', 'max:255'],
            'lot' => ['nullable', 'string', 'max:256'],
            'status' => ['nullable', Rule::in(array_keys(DossierStatusCatalog::STATUSES))],
            'processing' => ['nullable', Rule::in(array_keys(PortalDossierProcessing::FILTERS))],
            'professional' => ['nullable', 'string', 'max:190'],
            'service_ids' => ['nullable', 'array', 'list', 'max:250'],
            'service_ids.*' => ['bail', 'required', 'integer', 'min:1', 'distinct', Rule::in($services)],
            'company_ids' => ['nullable', 'array', 'list', 'max:250'],
            'company_ids.*' => ['bail', 'required', 'integer', 'min:1', 'distinct', Rule::in($companies)],
        ];
    }

    public function attributes(): array
    {
        return ['service_ids' => 'fiches CEE', 'service_ids.*' => 'fiche CEE',
            'company_ids' => 'sociétés clientes', 'company_ids.*' => 'société cliente'];
    }
}
