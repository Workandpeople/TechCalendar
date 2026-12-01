        <p class="text-sm text-slate-600" role="status">{{ $appointments->total() }} RDV dans cette vue. File commune à l’équipe ; une consultation ne marque rien comme reporté.</p>
        @if ($bulk)
            <section class="space-y-3 rounded-2xl border border-amber-200 bg-amber-50 p-4" aria-label="Confirmation globale Global+">
                @if ($bulk['snapshot'])
                    <p class="text-sm text-amber-950">{{ $bulk['count'] }} RDV à reporter correspondant à ces filtres, toutes pages confondues. Cette confirmation est commune à l’équipe et signifie que le travail sur Global+ est terminé.</p>
                    <form method="POST" action="{{ route('planner.appointment-changes.bulk') }}" class="space-y-3">@csrf @method('PATCH')
                        <input type="hidden" name="snapshot" value="{{ $bulk['snapshot'] }}">
                        <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="confirmed" value="1" required class="mt-1">Je confirme que toutes ces modifications ont été traitées manuellement sur Global+.</label>
                        <button class="gc-btn-primary" type="submit">Tout confirmer comme traité sur Global+ ({{ $bulk['count'] }})</button>
                    </form>
                @else
                    <p class="text-sm">Plus de {{ \App\Services\Crm\AppointmentChangeReviews::MAX_BULK }} RDV : affinez le filtre avant une confirmation globale.</p>
                @endif
            </section>
        @endif
        @forelse ($appointments as $appointment)
            @php($review = $presentations[$appointment->id]['review'])
            @php($dossier = $appointment->dossierOperation->dossier)
            @php($relevant = \App\Services\Crm\AppointmentChangeReviewScope::reasons($appointment->global_plus_review) !== [])
            <article id="rdv-{{ $appointment->id }}" class="space-y-4 rounded-2xl border bg-white p-4 sm:p-5">
                @include('planner.notification-lot-link', ['booking' => $appointment])
                <header class="flex flex-wrap items-start justify-between gap-3"><div><a class="gc-link font-semibold" href="{{ route('v2.dossiers.show', $dossier) }}">{{ $dossier->beneficiaryLabel() }}</a><p class="text-sm text-slate-600">{{ $dossier->reference }} · {{ $appointment->service?->name }} · {{ $dossier->legacy_lot_name }}</p><p class="mt-1 break-words text-sm">{{ $appointment->address }}</p></div><span class="rounded-full px-3 py-1 text-xs font-semibold {{ $appointment->global_plus_review_pending ? 'bg-amber-100 text-amber-950' : 'bg-emerald-50 text-emerald-900' }}">{{ ! $relevant ? 'Hors périmètre · historique conservé' : ($appointment->global_plus_review_pending ? 'À reporter sur Global+' : 'Reporté') }} · V{{ $appointment->global_plus_review_version }}</span></header>
                <p class="text-xs font-semibold text-teal-800">@foreach (\App\Services\Crm\AppointmentChangeReviewScope::reasons($appointment->global_plus_review) as $reason){{ ['planned' => 'RDV planifié', 'technician' => 'Technicien modifié', 'schedule' => 'Date/heure modifiée', 'problem' => 'Problème RDV', 'cancelled' => 'Dossier annulé'][$reason] }}{{ $loop->last ? '' : ' · ' }}@endforeach</p>
                <div class="grid gap-3 sm:grid-cols-2">@foreach (['before' => 'Avant les changements à reporter', 'after' => $appointment->global_plus_review_pending && $relevant ? 'État actuel à reporter' : 'Version enregistrée'] as $side => $label)
                    <div class="rounded-xl p-4 {{ $side === 'after' ? 'bg-teal-50' : 'bg-slate-50' }}"><h2 class="text-sm font-semibold">{{ $label }}</h2><p class="mt-2 font-semibold">{{ \Carbon\Carbon::parse($review[$side]['starts_at'])->tz('Europe/Paris')->format('d/m/Y à H:i') }} · {{ $review[$side]['duration_minutes'] }} min</p><p class="text-sm">{{ $review[$side]['technician'] }}</p>
                        @if (array_key_exists('operation_status', $review[$side]))<p class="mt-2 text-sm"><span class="font-semibold">État de la prestation :</span> {{ \App\Services\Crm\AppointmentChangeReviews::operationStatusLabel($review[$side]['operation_status']) }}</p>@endif
                        @if (array_key_exists('appointment_status', $review[$side]) && ($review[$side]['appointment_status'] !== 'scheduled' || empty($review[$side]['operation_status'])))<p class="text-sm"><span class="font-semibold">État du RDV :</span> {{ \App\Services\Crm\AppointmentChangeReviews::appointmentStatusLabel($review[$side]['appointment_status']) }}</p>@endif
                    </div>
                @endforeach</div>
                <p class="text-xs text-slate-600">Modifié par {{ $review['changed_by_name'] }} le {{ \Carbon\Carbon::parse($review['changed_at'])->tz('Europe/Paris')->format('d/m/Y à H:i') }}. @if ($appointment->trashed() || $appointment->status !== 'scheduled') Attention : le RDV a depuis été retiré du planning ou signalé ; vérifiez son dossier avant le report. @endif</p>
                @if (! $relevant)
                    <p class="text-sm text-slate-600">Cet historique n’alimente plus le compteur. Il n’a pas été marqué automatiquement comme traité sur Global+.</p>
                @elseif ($appointment->global_plus_review_pending)
                    <form method="POST" action="{{ route('planner.appointment-changes.update', $appointment->id) }}" class="flex flex-wrap items-center justify-between gap-3 border-t pt-4">@csrf @method('PATCH')<input type="hidden" name="version" value="{{ $appointment->global_plus_review_version }}"><input type="hidden" name="state" value="{{ $presentations[$appointment->id]['state'] }}"><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirmed" value="1" required>J’ai reporté cette version manuellement sur Global+</label><button type="submit" class="gc-btn-primary">Marquer comme reporté</button></form>
                @else
                    <p class="text-sm text-emerald-900">Report confirmé par {{ $review['acknowledged_by_name'] ?? 'l’équipe' }} le {{ \Carbon\Carbon::parse($review['acknowledged_at'])->tz('Europe/Paris')->format('d/m/Y à H:i') }}.</p>
                @endif
            </article>
        @empty
            <p class="rounded-2xl border bg-white p-6 text-slate-600">Aucun changement dans cette vue. Les nouveaux changements apparaîtront ici ; les anciens RDV ne sont pas repris automatiquement.</p>
        @endforelse
        {{ $appointments->links() }}
