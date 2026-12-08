<nav class="flex flex-wrap gap-2" aria-label="Vue des lots">
    <a data-ajax-list-native class="{{ $current === 'cards' ? 'gc-btn-primary' : 'gc-btn-secondary' }}" href="{{ route('manager.lots') }}" @if ($current === 'cards') aria-current="page" @endif>Cartes des lots</a>
    <a data-ajax-list-native class="{{ $current === 'list' ? 'gc-btn-primary' : 'gc-btn-secondary' }}" href="{{ route('manager.lots', ['view' => 'list']) }}" @if ($current === 'list') aria-current="page" @endif>Liste des lots</a>
    <a data-ajax-list-native class="{{ $current === 'dossiers' ? 'gc-btn-primary' : 'gc-btn-secondary' }}" href="{{ route('manager.lots', ['view' => 'dossiers']) }}" @if ($current === 'dossiers') aria-current="page" @endif>Liste des dossiers</a>
</nav>
