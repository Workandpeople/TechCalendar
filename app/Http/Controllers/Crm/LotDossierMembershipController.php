<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Dossier;
use App\Models\ExternalDelegataire;
use App\Models\Lot;
use App\Models\Service;
use App\Services\Crm\LotDossierMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class LotDossierMembershipController extends Controller
{
    private const COLUMNS = ['id', 'reference', 'company_name', 'first_name', 'last_name', 'legacy_label', 'city', 'postal_code'];

    public function __construct(private LotDossierMembership $membership) {}

    public function create(Request $request): View
    {
        $this->authorizeManagement($request);
        $delegataireId = $request->old('delegataire_id');
        $serviceId = $request->old('service_id');
        $ids = $request->old('dossiers');
        $prefill = $request->validate(['dossier' => ['nullable', 'integer', 'min:1']])['dossier'] ?? null;
        if ($prefill && ! $request->session()->hasOldInput()) {
            $dossier = Dossier::query()->findOrFail($prefill);
            $delegataireId = $dossier->delegataire_id;
            $serviceIds = $dossier->operations()->whereHas('service', fn ($query) => $query->catalog())->distinct()->pluck('service_id');
            $serviceId = $serviceIds->count() === 1 ? $serviceIds->first() : null;
            $ids = [$dossier->id];
        }
        $selected = is_array($ids) && is_numeric($delegataireId) && is_numeric($serviceId)
            ? $this->membership->candidates((int) $delegataireId, (int) $serviceId)->whereKey(array_slice(
                array_filter($ids, fn ($id) => is_scalar($id) && ctype_digit((string) $id)), 0, LotDossierMembership::MAX_SELECTION
            ))->get(self::COLUMNS)->map($this->option(...))
            : collect();

        return view('manager.lots.create-from-dossiers', [
            'delegataires' => ExternalDelegataire::query()->active()->where('kind', 'delegataire')->orderBy('name')->get(['id', 'name']),
            'services' => Service::query()->catalog()->orderBy('name')->get(['id', 'name', 'type']),
            'selected' => $selected, 'maxSelection' => LotDossierMembership::MAX_SELECTION,
            'delegataireId' => $delegataireId, 'serviceId' => $serviceId,
        ]);
    }

    public function candidates(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $request->validate([...$this->scopeRules(), 'q' => ['nullable', 'string', 'max:120']]);
        $matches = $this->membership->candidates((int) $data['delegataire_id'], (int) $data['service_id'], trim($data['q'] ?? ''))
            ->limit(31)->get(self::COLUMNS);

        return response()->json(['dossiers' => $matches->take(30)->map($this->option(...))->values(), 'more' => $matches->count() > 30])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManagement($request);
        $type = $request->input('type');
        $hybrid = $type === Lot::TYPE_HYBRID_LOCATION_CONTACT;
        $percentage = ['nullable', 'numeric', 'min:0.01', 'max:100'];
        $data = $request->validate([
            ...$this->scopeRules(), 'name' => ['required', 'string', 'max:190'], 'received_at' => ['required', 'date'],
            'type' => ['required', Rule::in(array_keys(Lot::types()))],
            'sampling_percentage' => [Rule::requiredIf(is_string($type) && Lot::requiresSamplingPercentageFor($type)), ...$percentage],
            'physical_sampling_percentage' => [Rule::requiredIf($hybrid), ...$percentage],
            'contact_sampling_percentage' => [Rule::requiredIf($hybrid), ...$percentage],
            'dossiers' => ['required', 'array', 'list', 'min:1', 'max:'.LotDossierMembership::MAX_SELECTION],
            'dossiers.*' => ['required', 'integer', 'min:1', 'distinct'],
        ], ['dossiers.required' => 'Sélectionne au moins un dossier.']);
        $lot = $this->membership->create($request->user(), $data, array_map('intval', $data['dossiers']));

        return redirect()->route('manager.lots.show', $lot)->with('status', 'Lot créé à partir de '.count($data['dossiers']).' dossier(s) CRM.');
    }

    public function edit(Request $request, Dossier $dossier): View
    {
        $this->authorizeManagement($request);
        $linked = LotDossierMembership::rowsForDossier($dossier)->with('lot:id,name')->orderBy('id')->first()?->lot;
        $lots = $linked ? collect() : $this->membership->candidateLots($dossier)->with('service:id,name')->orderBy('name')->get();

        return view('crm.dossiers.lot-membership', ['dossier' => $dossier, 'linked' => $linked, 'lots' => $lots]);
    }

    public function update(Request $request, Dossier $dossier): RedirectResponse
    {
        $this->authorizeManagement($request);
        $data = $request->validate(['lot_id' => ['required', 'integer', 'min:1']]);
        $lot = $this->membership->attach($request->user(), $dossier, (int) $data['lot_id']);

        return redirect()->route('v2.dossiers.show', $dossier)->with('status', 'Dossier rattaché au lot « '.$lot->name.' ».');
    }

    private function scopeRules(): array
    {
        return [
            'delegataire_id' => ['required', 'integer', Rule::exists('external_delegataires', 'id')->where('is_active', true)->where('kind', 'delegataire')],
            'service_id' => ['required', 'integer', Rule::exists('services', 'id')->whereNull('retired_at')],
        ];
    }

    private function authorizeManagement(Request $request): void
    {
        abort_unless(LotDossierMembership::allows($request->user()), 403);
    }

    private function option(Dossier $dossier): array
    {
        return ['id' => $dossier->id, 'name' => $dossier->beneficiaryLabel(), 'reference' => $dossier->reference,
            'locality' => trim($dossier->postal_code.' '.$dossier->city)];
    }
}
