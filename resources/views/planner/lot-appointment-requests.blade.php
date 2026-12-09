<x-layouts.app>
    <div class="space-y-5">
        <a class="gc-link" href="{{ route('planner.book') }}">Retour à la prise de RDV</a>
        <x-workspace-heading title="Demandes RDV des lots" eyebrow="Planning" description="Demandes transmises par les délégataires. Marquer une demande comme traitée ne change aucun rendez-vous." />
        @if (session('status'))<p class="gc-alert" role="status">{{ session('status') }}</p>@endif
        <nav class="flex flex-wrap gap-2" aria-label="État des demandes">
            <a class="{{ $reviewed ? 'gc-btn-secondary' : 'gc-btn-primary' }}" href="{{ route('planner.lot-appointment-requests') }}">En attente</a>
            <a class="{{ $reviewed ? 'gc-btn-primary' : 'gc-btn-secondary' }}" href="{{ route('planner.lot-appointment-requests', ['reviewed' => 1]) }}">Traitées</a>
        </nav>
        @forelse ($rows as $item)
            <article class="gc-card space-y-3 p-5">
                <header class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="font-semibold">{{ \App\Models\LotAppointmentRequest::KINDS[$item->kind] }} · {{ $item->lot->name }}</h2>
                    <span class="text-sm text-slate-600">{{ $item->delegataire?->name ?? 'Délégataire retiré' }} · {{ $item->created_at->format('d/m/Y H:i') }}</span>
                </header>
                @if ($item->requested_starts_at)<p class="text-sm">Créneau demandé : <strong>{{ $item->requested_starts_at->format('d/m/Y H:i') }}</strong></p>@endif
                <p class="whitespace-pre-wrap break-words text-sm">{{ $item->reason }}</p>
                <div class="flex flex-wrap items-center gap-2">
                    @if (auth()->user()->admin || auth()->user()->role === 0)
                        <a class="gc-btn-secondary" href="{{ route('manager.lots.show', $item->lot) }}">Voir le lot</a>
                    @endif
                    @if ($item->appointment && $item->appointment->status === \App\Models\Appointment::STATUS_SCHEDULED
                        && $item->appointment->starts_at?->equalTo($item->requested_starts_at)
                        && $item->delegataire_id === $item->lot->delegataire_id)
                        <a class="gc-btn-secondary" href="{{ route('manager.appointments', ['appointment_id' => $item->appointment_id, 'date' => $item->appointment->starts_at->toDateString(), 'technician_id' => $item->appointment->technician_id]) }}">Voir le RDV</a>
                    @endif
                    @unless ($reviewed)
                        <form method="POST" action="{{ route('planner.lot-appointment-requests.review', $item) }}">
                            @csrf
                            @method('PATCH')
                            <button class="gc-btn-primary">Marquer comme traitée</button>
                        </form>
                    @endunless
                </div>
            </article>
        @empty
            <p class="gc-card p-5 text-slate-600">Aucune demande {{ $reviewed ? 'traitée' : 'en attente' }}.</p>
        @endforelse
        {{ $rows->links() }}
    </div>
</x-layouts.app>
