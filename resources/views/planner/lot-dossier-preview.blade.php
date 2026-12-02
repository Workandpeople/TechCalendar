<x-layouts.app>
    <div class="mx-auto max-w-3xl space-y-4">
        <x-workspace-heading :title="$row->company_name ?: $row->customer_name" :eyebrow="$row->lot->name" :description="trim($row->address.' '.$row->postal_code.' '.$row->city)" />
        <p>{{ $row->statusLabel() }} @if ($row->internalReference()) · {{ $row->internalReference() }} @endif</p>
        @error('lot_appointment_id') <p class="rounded-lg bg-red-50 p-3 text-red-800" role="alert">{{ $message }}</p> @enderror
        @if ($canPrepare)
            <form method="POST" action="{{ route('planner.book.lots.appointments.dossier.prepare', $row) }}" class="gc-card space-y-3 p-5">
                @csrf
                <p>Cette ligne n’a pas encore de fiche CRM. Tu peux créer sa fiche pour retrouver les actions habituelles, sans placer le RDV ni envoyer de notification.</p>
                <button type="submit" class="gc-btn-primary">Créer et ouvrir la fiche CRM</button>
            </form>
        @endif
        @if (auth()->user()->admin || auth()->user()->role === 0)
            <section class="gc-card p-5" data-lot-follow-up-preview data-url="{{ route('manager.lots.appointments.follow-up', $row, false) }}"></section>
        @else
            <section class="gc-card p-5" data-lot-follow-up-preview data-notes-only data-url="{{ route('planner.book.lots.appointments.notes', $row, false) }}"></section>
        @endif
    </div>
</x-layouts.app>
