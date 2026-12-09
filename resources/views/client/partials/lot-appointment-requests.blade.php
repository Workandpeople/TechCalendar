<section id="lot-appointment-requests" class="gc-card space-y-4 p-5" aria-labelledby="lot-requests-heading">
    <h2 id="lot-requests-heading" class="font-semibold">Demandes au planning</h2>
    @if ($canRequest)
        <p class="text-sm text-slate-600">Une demande n’annule ni ne réserve de rendez-vous. L’équipe planning s’en charge après validation.</p>
        @if ($requestHistory->contains(fn ($item) => $item->kind === 'extra' && $item->reviewed_at === null))
            <p class="text-sm font-medium">Une demande de RDV supplémentaire est déjà en attente.</p>
        @else
            <form method="POST" action="{{ route('client.lots.appointment-requests.store', $lot) }}" class="max-w-xl space-y-2">
                @csrf
                <input type="hidden" name="kind" value="extra">
                <label class="block"><span class="gc-label">Dossiers concernés ou motif</span><textarea name="reason" class="gc-input" maxlength="1000" required></textarea></label>
                <button class="gc-btn-secondary">Demander un RDV supplémentaire</button>
            </form>
        @endif
    @endif
    @if ($requestHistory->isNotEmpty())
        <ul class="divide-y divide-slate-200 text-sm" aria-label="Dernières demandes">
            @foreach ($requestHistory as $item)
                <li class="flex flex-wrap items-baseline justify-between gap-2 py-2">
                    <span>{{ \App\Models\LotAppointmentRequest::KINDS[$item->kind] }} · {{ $item->created_at->format('d/m/Y H:i') }}</span>
                    <strong>{{ $item->reviewed_at ? 'Traitée par le planning' : 'En attente' }}</strong>
                </li>
            @endforeach
        </ul>
    @endif
</section>
