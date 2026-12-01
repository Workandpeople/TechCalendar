<x-layouts.app>
    <div class="mx-auto max-w-3xl space-y-4">
        <x-workspace-heading :title="$row->company_name ?: $row->customer_name" :eyebrow="$row->lot->name" :description="trim($row->address.' '.$row->postal_code.' '.$row->city)" />
        <p>{{ $row->statusLabel() }} @if ($row->internalReference()) · {{ $row->internalReference() }} @endif</p>
        @if (auth()->user()->admin || auth()->user()->role === 0)
            <section class="gc-card p-5" data-lot-follow-up-preview data-url="{{ route('manager.lots.appointments.follow-up', $row, false) }}"></section>
        @else
            <section class="gc-card p-5" data-lot-follow-up-preview data-notes-only data-url="{{ route('planner.book.lots.appointments.notes', $row, false) }}"></section>
        @endif
    </div>
</x-layouts.app>
