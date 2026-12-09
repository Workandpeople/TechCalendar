<x-layouts.app :crm-navigation="true">
    @php
        $planningRoute = (auth()->user()->admin || auth()->user()->role === 0) ? 'manager.appointments' : 'planner.tracking';
        $documentCount = $documents->total() + $legacyDocuments->total() + $lotDocuments->total();
    @endphp
    <div class="gc-dossier-detail space-y-5" data-dossier-id="{{ $dossier->id }}" @if(session('booking_queue_changed')) data-booking-queue-changed @endif>
        <a href="{{ route('v2.dossiers.index') }}" class="gc-link text-sm">← Tous les dossiers</a>
        <x-workspace-heading :title="$dossier->beneficiaryLabel()" eyebrow="Détail du dossier" :description="'Créé le '.$dossier->created_at?->format('d/m/Y').($dossier->listing_lot ? ' · Lot : '.$dossier->listing_lot : '')">
            @if (\App\Services\Crm\LotDossierMembership::allows(auth()->user()))
                @if ($membershipLot)
                    <a class="gc-btn-secondary" href="{{ route('manager.lots.show', $membershipLot) }}"><x-nav-icon name="lots" /> Voir le lot</a>
                @else
                    <a class="gc-btn-secondary" href="{{ route('v2.dossiers.lot.edit', $dossier) }}"><x-nav-icon name="lots" /> Rattacher à un lot</a>
                @endif
            @endif
            @if ($bookingActions->count() === 1)
                @include('crm.dossiers.detail.booking-actions', ['bookingAction' => $bookingActions->first()])
            @endif
            @can('update', $dossier)
                @if ($dossier->operations->count() === 1)
                    <a class="gc-btn-success" href="#changer-etat-{{ $dossier->operations->first()->id }}"><x-nav-icon name="edit" /> Changer l’état</a>
                @elseif ($dossier->operations->isNotEmpty())
                    <details>
                        <summary class="gc-btn-success"><x-nav-icon name="edit" /> Changer l’état</summary>
                        <div class="mt-2 grid gap-2">
                            @foreach ($dossier->operations as $operation)
                                <a class="gc-link text-sm" href="#changer-etat-{{ $operation->id }}">{{ $operation->service?->name ?: $operation->legacy_service_name ?: 'Fiche #'.$operation->id }}</a>
                            @endforeach
                        </div>
                    </details>
                @endif
            @endcan
            @if ($smsUnavailable === null)<a class="gc-btn-secondary" href="#composer-sms"><x-nav-icon name="comment" /> SMS</a>@endif
            <a class="gc-btn-secondary" href="{{ route('v2.dossiers.edit', $dossier) }}" data-dialog-target="modifier-dossier"><x-nav-icon name="edit" /> Modifier les informations</a>
        </x-workspace-heading>
        @can('delete', $dossier)
            <div class="flex justify-end"><a href="#supprimer-dossier" class="gc-link text-sm"><x-nav-icon name="trash" />Supprimer le dossier</a></div>
            <x-dossier-dialog id="supprimer-dossier" title="Supprimer ce dossier ?">
                <form method="POST" action="{{ route('v2.dossiers.destroy', $dossier) }}" class="space-y-3">
                    @csrf @method('DELETE')<input type="hidden" name="version" value="{{ $dossier->version }}"><input type="hidden" name="confirmed" value="1">
                    <p>Le dossier sera retiré des listes actives et des accès externes. Ses pièces, rendez-vous, historique et marquage de facturation seront conservés. Un gérant pourra le restaurer.</p>
                    <label class="gc-label">Motif (facultatif)<textarea name="reason" class="gc-input" maxlength="1000" rows="2"></textarea></label>
                    <footer class="gc-dialog-actions"><button type="button" data-dialog-close class="gc-btn-secondary">Annuler</button><button type="submit" class="gc-btn-danger">Confirmer la suppression</button></footer>
                </form>
            </x-dossier-dialog>
        @endcan
        @include('crm.dossiers.notice')
        @php($linkedStatus = session('linked_lot_status'))
        @if (is_array($linkedStatus) && $linkedStatus['dossier'] === $dossier->id)
            <x-dossier-dialog id="etat-dossier-jumeau" title="Appliquer aussi cet état au dossier jumeau ?">
                <form method="POST" action="{{ route('v2.dossiers.operations.linked-status', [$dossier, $linkedStatus['operation']]) }}" class="space-y-3">
                    @csrf
                    <input type="hidden" name="token" value="{{ $linkedStatus['token'] }}">
                    <p class="font-semibold">{{ $linkedStatus['label'] }} · {{ $linkedStatus['reference'] }}</p>
                    <p>Nouvel état : {{ $linkedStatus['state'] }}. Le premier dossier est déjà enregistré.</p>
                    <footer class="gc-dialog-actions">
                        <button type="button" class="gc-btn-secondary" data-dialog-close>Garder le changement sur le premier</button>
                        <button type="submit" class="gc-btn-primary">Modifier aussi le dossier jumeau</button>
                    </footer>
                </form>
            </x-dossier-dialog>
            <a href="#etat-dossier-jumeau" class="gc-link text-sm" data-linked-status-offer>Modifier aussi le dossier jumeau</a>
        @endif
        @php($billingSummary = \App\Services\Crm\DossierBillingService::summary($dossier))
        <div class="flex flex-wrap items-center gap-2">
            <a href="#facturation" class="inline-block"><x-billing-badge :label="$billingSummary['label']" :tone="$billingSummary['tone']" /></a>
            @if ($billingSummary['tone'] !== 'slate')<x-billing-date :date="\App\Services\Crm\DossierBillingService::firstMarkedAt($dossier)" />@endif
        </div>
        <nav class="gc-dossier-tabs" aria-label="Sections du dossier">
            @foreach (['documents' => ['Documents', 'document'], 'commentaires' => ['Commentaires', 'comment'], 'synthese' => ['Dossier', 'dossiers'], 'prestations' => ['Statut et fiches', 'services'], 'facturation' => ['Facturation', 'check'], 'rendez-vous' => ['Rendez-vous', 'planning'], 'capcee' => ['CAPCEE', 'upload'], 'historique' => ['Historique', 'tracking']] as $id => [$label, $icon])
                <a href="#{{ $id }}"><x-nav-icon :name="$icon" />{{ $label }}</a>
            @endforeach
            @can('update', $dossier)<a href="#email-dossier"><x-nav-icon name="mail" />Emails</a>@endcan
            @can('update', $dossier)<a href="#global-plus"><x-nav-icon name="services" />Global+</a>@endcan
        </nav>
        <div class="gc-dossier-columns">
            <div class="gc-dossier-main" aria-label="Documents, commentaires et informations du dossier">
                @include('crm.dossiers.detail.documents')
                @include('crm.dossiers.detail.comments')
                @include('crm.dossiers.detail.mail')
                @if ($smsUnavailable === null)@include('crm.dossiers.detail.sms')@endif
                @include('crm.dossiers.detail.information')
                @can('update', $dossier) @include('crm.dossiers.detail.global-plus') @endcan
                @include('crm.dossiers.detail.capcee')
            </div>
            <aside class="gc-dossier-side" aria-label="Suivi du dossier">
                @include('crm.dossiers.detail.operations')
                @include('crm.dossiers.detail.billing')
                @include('crm.dossiers.detail.appointments')
                @include('crm.dossiers.detail.contacts')
                @include('crm.dossiers.detail.history')
            </aside>
        </div>
        <x-dossier-dialog id="modifier-dossier" title="Modifier les informations du dossier" :reopen="$errors->any() && old('_form') === 'information'">
            @include('crm.dossiers.form-fields')
        </x-dossier-dialog>
    </div>
</x-layouts.app>
