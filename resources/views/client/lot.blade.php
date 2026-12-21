<x-layouts.app>
    @php
        $categories = collect(['physical' => 'RDV physiques', 'contact' => 'Contacts'])
            ->filter(fn ($label, $key) => $stats[$key] !== null);
    @endphp
    <div class="space-y-6">
        <a class="gc-link" href="{{ route('client.lots') }}">← Mes lots</a>
        <x-workspace-heading :title="$lot->name" :eyebrow="\App\Models\Lot::statusLabelFor($lot->status)" :description="'Réception : '.($lot->received_at?->format('d/m/Y') ?: 'non renseignée')" />
        @if (session('status'))<p class="gc-alert" role="status">{{ session('status') }}</p>@endif
        @if ($errors->any())<p class="gc-alert" role="alert">{{ $errors->first() }}</p>@endif
        @if ($showProfessional)<p class="text-sm font-semibold">Remise prévisionnelle : {{ $lot->expected_delivery_on?->format('d/m/Y') ?? 'non renseignée' }}</p>@endif
        @include('client.partials.report-exports', ['exportLot' => $lot->name])
        <section class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
            <div class="gc-card p-5">
                <p class="text-sm text-slate-500">{{ $professional !== '' ? 'Dossiers correspondant au filtre' : 'Dossiers du lot' }}</p>
                <p class="mt-2 text-2xl font-semibold">{{ $rows->total() }}</p>
            </div>
            @include('client.partials.lot-progress', ['statistics' => $stats])
        </section>
        @if ($restricted)<p class="text-sm text-slate-500">Seuls les dossiers autorisés sont affichés. Les résultats globaux du lot sont masqués lorsque des catégories sont restreintes.</p>@endif
        @if ($showProfessional)
            <form method="GET" action="{{ route('client.lots.show', $lot) }}" class="flex flex-wrap items-end gap-2">
                <div class="min-w-0 flex-1 sm:max-w-sm">
                    <label class="gc-label" for="professional">Professionnel</label>
                    <input type="search" class="gc-input" id="professional" name="professional" value="{{ $professional }}" maxlength="190" placeholder="Nom du professionnel">
                </div>
                <button class="gc-btn-primary">Filtrer</button>
                @if ($professional !== '')<a class="gc-btn-secondary" href="{{ route('client.lots.show', $lot) }}">Effacer</a>@endif
            </form>
        @endif
        <div class="overflow-x-auto rounded-xl border border-slate-200">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50">
                    <tr>
                        @foreach (['Bénéficiaire / site', ...($showProfessional ? ['Professionnel'] : []), 'Lieu d’inspection', 'État'] as $label)
                            <th class="p-4">{{ $label }}</th>
                        @endforeach
                        @foreach ($categories as $label)
                            <th class="p-4">Résultat · {{ $label }}</th>
                        @endforeach
                        @if ($showProfessional)
                            <th class="p-4">RDV prévu</th><th class="p-4">Visite effectuée</th><th class="p-4">Rapport partagé</th>
                        @endif
                        @if ($canRequest)<th class="p-4">Demande au planning</th>@endif
                        @if ($showUploads)<th class="p-4">Documents</th>@endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($rows as $row)
                        @php
                            $detail = $lotDetails[$row->id] ?? [];
                            $appointment = $detail['appointment'] ?? null;
                            $report = $detail['report'] ?? null;
                        @endphp
                        <tr>
                            <td class="p-4 font-medium">{{ $row->company_name ?: $row->customer_name }}<p class="text-xs text-slate-500">{{ $row->site_name }}</p></td>
                            @if ($showProfessional)<td class="p-4" data-client-professional>{{ trim((string) $row->installer_name) ?: 'Non renseigné' }}</td>@endif
                            <td class="p-4">{{ $row->address }}<p>{{ $row->postal_code }} {{ $row->city }}</p></td>
                            <td class="p-4">
                                {{ $detail['status'] ?? $row->statusLabel() }}
                                @if (! $showProfessional && isset($report['outcome']))
                                    <p class="mt-1"><x-report-outcome :outcome="$report['outcome']" /></p>
                                @endif
                            </td>
                            @foreach ($categories as $key => $label)
                                @php($result = $row->{$key.'_satisfaction'})
                                <td class="p-4">{{ $result === null ? 'Non évalué' : ($result ? 'Satisfaisant' : 'Non satisfaisant') }}</td>
                            @endforeach
                            @if ($showProfessional)
                                <td class="p-4 whitespace-nowrap">{{ $appointment?->starts_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                <td class="p-4 whitespace-nowrap">{{ $detail['inspected_on'] ?? '—' }}</td>
                                <td class="p-4">
                                    @if ($report)
                                        <a class="gc-link" href="{{ $report['url'] }}" target="_blank" rel="noopener">Ouvrir le rapport</a>
                                        <p class="mt-1 text-xs">
                                            @if ($report['outcome'])<x-report-outcome :outcome="$report['outcome']" />
                                            @else Avis non renseigné @endif
                                        </p>
                                    @else
                                        <span class="text-slate-500">—</span>
                                    @endif
                                </td>
                            @endif
                            @if ($canRequest)
                                <td class="p-4">
                                    @if ($detail['can_cancel'] ?? false)
                                        @php($cancellationKey = $appointment->id.':'.$appointment->starts_at->toIso8601String())
                                        @if (isset($openCancellations[$cancellationKey]))
                                            <span class="text-slate-600">Annulation demandée</span>
                                        @else
                                            <details class="min-w-52">
                                                <summary class="gc-link cursor-pointer">Demander l’annulation</summary>
                                                <form method="POST" action="{{ route('client.lots.appointment-requests.store', $lot) }}" class="mt-2 space-y-2">
                                                    @csrf
                                                    <input type="hidden" name="kind" value="cancellation">
                                                    <input type="hidden" name="row_id" value="{{ $row->id }}">
                                                    <input type="hidden" name="appointment_id" value="{{ $appointment->id }}">
                                                    <input type="hidden" name="starts_at" value="{{ $appointment->starts_at->toIso8601String() }}">
                                                    <label class="block"><span class="gc-label">Motif</span><textarea name="reason" class="gc-input" maxlength="1000" required></textarea></label>
                                                    <button class="gc-btn-secondary">Envoyer la demande</button>
                                                </form>
                                            </details>
                                        @endif
                                    @endif
                                </td>
                            @endif
                            @if ($showUploads)
                                <td class="p-4">
                                    @if (isset($uploadDossiers[$row->id]))
                                        <a class="gc-link" href="{{ route('client.dossiers.show', $uploadDossiers[$row->id]) }}#client-document-upload">Ajouter un document</a>
                                    @else
                                        <span class="text-slate-500">Dépôt indisponible</span>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ 3 + 4 * (int) $showProfessional + (int) $showUploads + (int) $canRequest + $categories->count() }}" class="p-6 text-slate-500">{{ $professional !== '' ? 'Aucun dossier de ce lot ne correspond au professionnel recherché.' : 'Aucun dossier dans ce lot.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $rows->links() }}
        @if ($canRequest || $requestHistory->isNotEmpty())
            @include('client.partials.lot-appointment-requests')
        @endif
    </div>
</x-layouts.app>
