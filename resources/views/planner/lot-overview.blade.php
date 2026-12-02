<x-layouts.app>
    <div class="space-y-4">
        <x-workspace-heading :title="$lot->name" :eyebrow="$lot->typeLabel()" description="Dossiers et rendez-vous rattachés au lot." />
        <section class="gc-card overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50"><tr><th class="p-3" scope="col">Action</th><th class="p-3" scope="col">Dossier</th><th class="p-3" scope="col">Statut</th><th class="p-3" scope="col">Rendez-vous</th></tr></thead>
                <tbody class="divide-y divide-slate-200">
                    @forelse ($rows as $row)
                        @php($state = \App\Services\Crm\LotDossierStatus::forRow($row))
                        <tr @class(['bg-orange-200' => ($state['key'] ?? null) === 'problem'])>
                            <td class="p-3"><a class="gc-link" href="{{ route('planner.book.lots.appointments.dossier', $row) }}">Voir</a></td>
                            <td class="p-3">{{ $row->company_name ?: $row->customer_name }}</td>
                            <td class="p-3">{{ $state['label'] ?? $row->statusLabel() }}</td>
                            <td class="p-3">{{ $row->appointment?->starts_at?->format('d/m/Y à H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td class="p-5" colspan="4">Aucun dossier dans ce lot.</td></tr>
                    @endforelse
                </tbody>
            </table>
            <div class="p-3">{{ $rows->links() }}</div>
        </section>
    </div>
</x-layouts.app>
