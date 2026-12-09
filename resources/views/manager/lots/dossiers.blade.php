<x-layouts.app>
    <div class="space-y-5">
        <x-workspace-heading title="Dossiers des lots" eyebrow="Campagnes de contrôle" description="Tous les dossiers de lots, dans un seul tableau.">
            <a href="{{ route('manager.lots.from-dossiers') }}" class="gc-btn-secondary"><x-nav-icon name="plus" /> Créer depuis des dossiers</a>
        </x-workspace-heading>
        @include('manager.lots.view-switch', ['current' => 'dossiers'])
        <form class="gc-card grid items-end gap-3 p-4 md:grid-cols-2 xl:grid-cols-5" action="{{ route('manager.lots') }}">
            <input type="hidden" name="view" value="dossiers">
            <label class="block"><span class="gc-label">Rechercher</span><input class="gc-input" type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Bénéficiaire, référence, lot…"></label>
            <label class="block"><span class="gc-label">Lot</span><select class="gc-input" name="lot_id" data-searchable><option value="">Tous les lots</option>
                @foreach ($lots as $lot)<option value="{{ $lot->id }}" @selected(($filters['lot_id'] ?? null) == $lot->id)>{{ $lot->name }}</option>@endforeach
            </select></label>
            <label class="block"><span class="gc-label">Prestation</span><select class="gc-input" name="service_id" data-searchable><option value="">Toutes les prestations</option>
                @foreach ($services as $service)<option value="{{ $service->id }}" @selected(($filters['service_id'] ?? null) == $service->id)>{{ $service->name }}</option>@endforeach
            </select></label>
            <label class="block"><span class="gc-label">Statut du dossier</span><select class="gc-input" name="dossier_status"><option value="">Tous les statuts</option>
                @foreach ($statuses as $key => $state)<option value="{{ $key }}" @selected(($filters['dossier_status'] ?? null) === $key)>{{ $state['label'] }}</option>@endforeach
            </select></label>
            <div class="flex flex-wrap items-center gap-2"><button class="gc-btn-primary">Filtrer</button><a class="gc-link" href="{{ route('manager.lots', ['view' => 'dossiers']) }}">Réinitialiser</a></div>
        </form>
        <section class="gc-card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-50"><tr>
                        @foreach (['Action', 'Bénéficiaire', 'Lot', 'Prestation', 'Statut du dossier', 'Traitement', 'Date du RDV'] as $label)
                            <th scope="col" class="whitespace-nowrap px-4 py-3">{{ $label }}</th>
                        @endforeach
                    </tr></thead>
                    <tbody class="divide-y divide-slate-200">
                        @forelse ($rows as $row)
                            @php($state = \App\Services\Crm\LotDossierStatus::forRow($row))
                            <tr @class(['bg-orange-200' => ($state['key'] ?? null) === 'problem', 'bg-yellow-50' => ($state['key'] ?? null) !== 'problem' && ($row->appointment_id || $row->status === \App\Models\LotAppointment::STATUS_PLACED)])>
                                <td class="px-4 py-3"><a class="gc-btn-soft" href="{{ route('manager.lots.show', [$row->lot, 'focus_row' => $row->id]) }}" aria-label="Voir {{ $row->customer_name }}">Voir</a></td>
                                <td class="px-4 py-3"><strong>{{ $row->company_name ?: $row->customer_name }}</strong><br><span class="text-slate-600">{{ $row->postal_code }} {{ $row->city }}</span></td>
                                <td class="px-4 py-3"><a class="gc-link" href="{{ route('manager.lots.show', $row->lot) }}">{{ $row->lot->name }}</a></td>
                                <td class="px-4 py-3">{{ ($row->service ?? $row->lot->service)?->name ?? '—' }}</td>
                                <td class="px-4 py-3">{{ $state['label'] ?? '—' }}</td>
                                <td class="px-4 py-3">{{ $row->statusLabel() }}</td>
                                <td class="whitespace-nowrap px-4 py-3">{{ $row->appointment?->starts_at?->format('d/m/Y H:i') ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td class="p-8 text-center text-slate-600" colspan="7">Aucun dossier ne correspond aux filtres.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $rows->links() }}</div>
        </section>
    </div>
</x-layouts.app>
