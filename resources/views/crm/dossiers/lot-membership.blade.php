<x-layouts.app :crm-navigation="true">
    <div class="mx-auto max-w-3xl space-y-5">
        <a href="{{ route('v2.dossiers.show', $dossier) }}" class="gc-link text-sm">← Retour au dossier</a>
        <x-workspace-heading title="Rattacher à un lot" eyebrow="Dossier CRM" icon="lots"
            :description="$dossier->beneficiaryLabel().' · '.$dossier->reference" />

        <section class="gc-card p-5 sm:p-6">
            @if ($linked)
                <h2 class="text-lg font-semibold">Ce dossier est déjà rattaché</h2>
                <p class="my-3 text-sm text-slate-600">Lot : {{ $linked->name }}</p>
                <a class="gc-btn-secondary" href="{{ route('manager.lots.show', $linked) }}">Voir le lot</a>
            @elseif ($lots->isEmpty())
                <h2 class="text-lg font-semibold">Aucun lot compatible</h2>
                <p class="my-3 text-sm text-slate-600">Seuls les lots non archivés du même délégataire et correspondant à une prestation unique du dossier sont proposés.</p>
                <a class="gc-btn-secondary" href="{{ route('manager.lots.from-dossiers', ['dossier' => $dossier->id]) }}">Créer un lot depuis des dossiers</a>
            @else
                <form method="POST" action="{{ route('v2.dossiers.lot.update', $dossier) }}" class="space-y-5">
                    @csrf
                    @method('PUT')
                    <p class="text-sm text-slate-600">Le dossier apparaît dans le suivi du lot. Ses RDV, ses rapports et ses droits d’accès restent inchangés.</p>
                    <div>
                        <label class="gc-label" for="membership-lot">Lot de destination</label>
                        <select id="membership-lot" name="lot_id" class="gc-input" data-searchable required>
                            <option value="">Choisir un lot</option>
                            @foreach ($lots as $lot)
                                <option value="{{ $lot->id }}" @selected(old('lot_id') == $lot->id)>{{ $lot->name }} · {{ $lot->service?->name }} · {{ $lot->statusLabel() }}</option>
                            @endforeach
                        </select>
                        @error('lot_id') <p role="alert" class="mt-2 text-sm text-rose-700">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-wrap justify-end gap-2">
                        <a class="gc-btn-secondary" href="{{ route('v2.dossiers.show', $dossier) }}">Annuler</a>
                        <button class="gc-btn-primary" type="submit"><x-nav-icon name="lots" /> Rattacher le dossier</button>
                    </div>
                </form>
            @endif
        </section>
    </div>
</x-layouts.app>
