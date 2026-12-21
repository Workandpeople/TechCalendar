<nav class="flex flex-wrap gap-2" aria-label="Vue des lots">
    <a data-ajax-list-native class="{{ $current === 'cards' ? 'gc-btn-primary' : 'gc-btn-secondary' }}" href="{{ route('manager.lots', ['view' => 'cards']) }}" @if ($current === 'cards') aria-current="page" @endif>Cartes des lots</a>
    <a data-ajax-list-native class="{{ $current === 'list' ? 'gc-btn-primary' : 'gc-btn-secondary' }}" href="{{ route('manager.lots', ['view' => 'list']) }}" @if ($current === 'list') aria-current="page" @endif>Liste des lots</a>
    <a data-ajax-list-native class="{{ $current === 'dossiers' ? 'gc-btn-primary' : 'gc-btn-secondary' }}" href="{{ route('manager.lots', ['view' => 'dossiers']) }}" @if ($current === 'dossiers') aria-current="page" @endif>Liste des dossiers</a>
</nav>
<script>
    (() => {
        try {
            const key = 'techcalendar.lots.view.' + @json(auth()->id());
            const url = new URL(location.href);
            const saved = localStorage.getItem(key);
            if (!url.search && !url.hash && @json(!session('status') && !$errors->any()) && ['list', 'dossiers'].includes(saved)) {
                url.searchParams.set('view', saved);
                location.replace(url.href);
                return;
            }
            localStorage.setItem(key, @json($current));
        } catch { /* Le lien de l’onglet fonctionne aussi sans stockage local. */ }
    })();
</script>
