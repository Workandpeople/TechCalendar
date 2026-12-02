<form method="POST" action="{{ route('client.dossiers.processing', $dossier) }}" data-portal-dossier-processing>
    @csrf
    @method('PUT')
    <input type="hidden" name="processed" value="0">
    <label class="inline-flex cursor-pointer items-center gap-2 whitespace-nowrap">
        <input type="checkbox" class="gc-check" name="processed" value="1"
            aria-label="Marquer le dossier {{ $dossier->beneficiaryLabel() }} comme traité" @checked($dossier->portal_processed_at)>
        <span data-processing-label>{{ $dossier->portal_processed_at ? 'Traité' : 'À traiter' }}</span>
    </label>
    <p class="mt-1 text-xs text-slate-600" role="status" data-processing-feedback></p>
    <noscript><button class="gc-btn-secondary mt-2">Enregistrer</button></noscript>
</form>
