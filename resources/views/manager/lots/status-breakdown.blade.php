<ul class="flex flex-wrap gap-1.5" aria-label="Statuts des dossiers">
    @foreach ($lot['dossier_summary']['counts'] as $key => $status)
        <li data-lot-dossier-status="{{ $key }}" @class([
            'inline-flex items-baseline gap-1 rounded-full px-2.5 py-1 text-xs',
            'bg-orange-200 text-orange-950' => $key === 'problem',
            'bg-slate-100 text-slate-700' => $key !== 'problem',
        ])>
            <span class="tabular-nums">{{ $status['count'] }} {{ ($compact ?? false) && $key === 'problem' ? 'problème(s) RDV' : $status['label'] }}</span>
        </li>
    @endforeach
</ul>
@if ($latestVisit = $lot['dossier_summary']['latest_awaiting_visit_at'])
    <p class="mt-2 text-xs" style="color:var(--gc-text-soft);">
        Dernier RDV en attente de visite :
        <time class="font-semibold" datetime="{{ $latestVisit->toIso8601String() }}">{{ $latestVisit->copy()->tz('Europe/Paris')->format('d/m/Y H:i') }}</time>
    </p>
@endif
