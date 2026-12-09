<section class="gc-card overflow-hidden" aria-label="Liste des lots">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50">
                <tr>
                    <th scope="col" class="px-4 py-3">Lot</th>
                    <th scope="col" class="whitespace-nowrap px-4 py-3">Statut du lot</th>
                    <th scope="col" class="px-4 py-3 text-right">Dossiers</th>
                    <th scope="col" class="min-w-52 px-4 py-3">Statuts des dossiers</th>
                    <th scope="col" class="px-4 py-3">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-200">
                @forelse ($lots as $lot)
                    <tr class="align-top">
                        <th scope="row" class="min-w-52 px-4 py-3 font-normal">
                            <a class="gc-link font-semibold" href="{{ $lot['show_url'] }}">{{ $lot['title'] }}</a>
                            <p class="mt-1 text-xs text-slate-600">{{ $lot['type_label'] }}</p>
                            @if ($lot['service_label'])
                                <p class="mt-1 text-xs text-slate-600">{{ $lot['service_label'] }}</p>
                            @endif
                            @if ($lot['delegataire'])
                                <p class="mt-1 text-xs text-slate-600">Délégataire : {{ $lot['delegataire'] }}</p>
                            @endif
                            @if ($lot['expected_delivery_label'])
                                <p class="mt-1 text-xs font-semibold">Remise prévisionnelle : {{ $lot['expected_delivery_label'] }}</p>
                            @endif
                        </th>
                        <td class="whitespace-nowrap px-4 py-3">
                            <span class="rounded-full px-2.5 py-1 text-xs font-semibold" style="background:{{ $lot['status_background'] }};color:{{ $lot['status_color'] }};">
                                {{ $lot['status_label'] }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-right font-semibold tabular-nums">{{ $lot['appointments_count'] }}</td>
                        <td class="px-4 py-3">
                            @if ($lot['dossier_summary']['counts'] !== [])
                                @include('manager.lots.status-breakdown')
                            @else
                                <span class="text-slate-600">Aucun dossier</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap gap-2">
                                <button type="button" class="gc-btn-soft lot-action-trigger" data-lot-id="{{ $lot['id'] }}" aria-label="Modifier le lot {{ $lot['title'] }}">Modifier</button>
                                <a class="gc-btn-soft whitespace-nowrap" data-lot-synthesis-link href="{{ route('manager.lots.synthesis.show', $lot['id']) }}">
                                    <x-nav-icon name="eye" /> {{ $lot['synthesis_name'] ? 'Consulter la synthèse' : 'Ajouter une synthèse' }}
                                </a>
                            </div>
                            @include('manager.lots.action-payload')
                        </td>
                    </tr>
                @empty
                    <tr><td class="p-8 text-center text-slate-600" colspan="5">Aucun lot ne correspond aux filtres.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
