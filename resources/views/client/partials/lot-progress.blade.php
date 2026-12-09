<div @class(['grid gap-3', 'sm:grid-cols-2' => ! ($compact ?? false)])>
    @foreach (['physical' => 'RDV physiques', 'contact' => 'Contacts'] as $channel => $label)
        @if ($data = $statistics[$channel] ?? null)
            <div class="{{ ($compact ?? false) ? 'rounded-xl border border-slate-200 p-3' : 'gc-card p-5' }}">
                <p class="text-sm font-semibold">{{ $label }}</p>
                <p class="mt-1 text-lg font-semibold">{{ $data['completed_count'] }} / {{ $data['target_count'] }} <span class="text-xs font-normal text-slate-600">traités / objectif</span></p>
                <p class="mt-1 text-xs text-slate-600">Taux cible des contrôles : {{ $data['control_target_percentage'] === null ? 'non défini' : number_format($data['control_target_percentage'], 2, ',', ' ').' %' }}</p>
                <p class="mt-1 text-xs text-slate-600">Satisfaisants sur le lot : {{ $data['satisfied_share'] === null ? '—' : number_format($data['satisfied_share'], 2, ',', ' ').' %' }}</p>
                <p class="mt-1 text-xs text-slate-600">{{ $data['raw_satisfied_count'] }} satisfaisant(s) · {{ $data['raw_unsatisfied_count'] }} non satisfaisant(s)</p>
            </div>
        @endif
    @endforeach
</div>
