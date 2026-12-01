<section class="rounded-xl border border-slate-200 p-4">
    <input type="hidden" name="client_tracking_enabled" value="0">
    <label class="flex items-center gap-2 font-semibold"><input type="checkbox" name="client_tracking_enabled" value="1" @checked(old('client_tracking_enabled', $lot['client_tracking_enabled']))> Suivi client</label>
    <p class="mb-3 mt-2 text-sm text-slate-600">Associez les professionnels de la colonne N à un client. Seuls les dossiers du lot avec un RDV placé et un accès activé seront partagés.</p>
    <div class="space-y-2" data-lot-client-tracking>
        @forelse ($trackingProfessionals as $key => $professional)
            <details class="rounded-lg border border-slate-200 px-3 py-2" data-tracking-professional data-key="{{ $key }}" data-client="{{ $professional['client'] }}" data-enabled="{{ $professional['enabled'] ? '1' : '0' }}">
                <summary class="cursor-pointer">{{ $professional['name'] }}{{ $professional['siren'] ? ' · '.$professional['siren'] : '' }} @if ($professional['enabled']) <span class="text-sm text-emerald-800">· Accès activé</span> @endif</summary>
                <div data-tracking-fields class="space-y-2 pt-2"></div>
            </details>
        @empty
            <p class="text-sm text-slate-500">Aucun professionnel renseigné dans ce lot.</p>
        @endforelse
        <template data-tracking-template>
            <label class="block text-sm">Client lié<select class="gc-input mt-1" data-searchable data-tracking-client>
                <option value="">Aucun client</option>
                @foreach ($trackingClients as $client)
                    <option value="{{ $client->id }}">{{ $client->name }}{{ $client->company_name && $client->company_name !== $client->name ? ' · '.$client->company_name : '' }}</option>
                @endforeach
            </select></label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" value="1" data-tracking-enabled> Autoriser l’accès aux dossiers placés</label>
        </template>
    </div>
</section>
