<x-layouts.app title="RDV modifiés · À reporter sur Global+">
    <section class="mx-auto max-w-6xl space-y-5 p-4 sm:p-6" data-appointment-change-list>
        <header><p class="text-sm font-semibold text-teal-700">SUIVI PLANNING</p><h1 class="text-2xl font-bold">RDV modifiés</h1><p class="mt-2 text-sm text-slate-600">À reporter : changement de technicien, de date/heure, planification de « Prise de RDV » vers « RDV en attente de visite », ou passage d’attente de visite vers « Problème RDV » ou « Dossier annulé ». Aucun mail ni transfert API automatique.</p></header>
        @if (session('status'))<p role="status" class="rounded-xl bg-emerald-50 p-4 text-emerald-900">{{ session('status') }}</p>@endif
        @if ($errors->any())<div role="alert" class="rounded-xl bg-rose-50 p-4 text-rose-900">{{ $errors->first() }}</div>@endif
        <form method="GET" class="grid gap-3 rounded-2xl border bg-white p-4 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_180px_auto]" data-review-filters>
            <label class="gc-label">Dossier / lot<input class="gc-input mt-1" type="search" name="q" maxlength="120" value="{{ $filters['q'] ?? '' }}" placeholder="Nom, référence, numéro de lot"></label>
            <label class="gc-label">Suivi<select class="gc-input mt-1" name="status" data-review-status>
                @foreach (['pending' => 'À reporter', 'done' => 'Reportés', 'all' => 'Tous les reports', 'excluded' => 'Historiques hors périmètre'] as $key => $label)
                    <option value="{{ $key }}" data-base-label="{{ $label }}" @selected(($filters['status'] ?? 'pending') === $key)>{{ $label }} ({{ $statusCounts[$key] }})</option>
                @endforeach
            </select></label>
            <label class="gc-label">Fiche technique<select class="gc-input mt-1" name="service_id" data-review-services data-native-select><option value="">Toutes les fiches</option>@foreach ($serviceOptions as $option)<option value="{{ $option['id'] }}" @selected((int) ($filters['service_id'] ?? 0) === $option['id'])>{{ $option['name'] }} · {{ $option['total'] }} RDV ({{ $option['planned'] }} planifiés, {{ $option['modified'] }} modifiés)</option>@endforeach @if (filled($filters['service_id'] ?? null) && ! collect($serviceOptions)->contains('id', (int) $filters['service_id']))<option value="{{ $filters['service_id'] }}" selected>Fiche sélectionnée · 0 RDV</option>@endif</select></label>
            <button class="gc-btn-primary self-end" type="submit">Filtrer</button>
        </form>
        <p class="text-xs text-slate-500" data-review-refresh-status role="status">Actualisation toutes les 30 secondes, suspendue pendant une confirmation. Le filtre agit uniquement sur cette liste ; la pastille reste commune à l’équipe.</p>
        <div data-review-results class="space-y-5">@include('planner.appointment-changes-results')</div>
    </section>
</x-layouts.app>
