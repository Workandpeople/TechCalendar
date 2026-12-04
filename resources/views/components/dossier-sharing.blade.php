@props(['action', 'visible' => false, 'delegataireVisible' => false, 'label', 'hint' => null, 'compact' => false, 'delegataireOnly' => false])
@php
    $audience = \App\Services\Crm\ContentAudience::key($visible, $delegataireVisible, $delegataireOnly);
    $labels = \App\Services\Crm\ContentAudience::labels($delegataireOnly);
@endphp
<div class="gc-sharing" data-audience="{{ $audience }}">
    @php($dialogId = 'partage-'.sha1($action))
    @if ($compact)
        <a href="#{{ $dialogId }}" class="gc-audience-badge gc-sharing-compact" data-audience="{{ $audience }}" title="{{ $labels[$audience] }} · Modifier l’accès à {{ $label }}" aria-label="Modifier l’accès à {{ $label }} : {{ $labels[$audience] }}"><x-nav-icon :name="$audience === 'internal' ? 'lock' : 'users'" /><span>{{ ['internal' => 'Privé', 'client' => 'Client', 'shared' => 'Client + dél.', 'delegataire' => 'Délégataire'][$audience] }}</span><x-nav-icon name="edit" /></a>
    @else
    <span class="gc-audience-badge" data-audience="{{ $audience }}"><x-nav-icon :name="$audience === 'internal' ? 'lock' : 'users'" />{{ $labels[$audience] }}</span>
    <a href="#{{ $dialogId }}" class="gc-sharing-editor text-xs underline">Modifier l’accès<span class="sr-only"> à {{ $label }}</span></a>
    @endif
    <x-dossier-dialog :id="$dialogId" :title="'Accès : '.$label">
        <form method="POST" action="{{ $action }}" class="mt-2 space-y-2">
            @csrf @method('PATCH')
            <label class="gc-label">Destinataires
                <select class="gc-input" name="audience" aria-label="Destinataires de {{ $label }}">
                    @foreach ($labels as $value => $title)<option value="{{ $value }}" @selected($audience === $value)>{{ $title }}</option>@endforeach
                </select>
            </label>
            <footer class="gc-dialog-actions"><button type="button" class="gc-btn-secondary" data-dialog-close>Annuler</button><button class="gc-btn-primary" type="submit">Appliquer</button></footer>
        </form>
    </x-dossier-dialog>
    @if ($hint)<span class="text-xs text-slate-500">{{ $hint }}</span>@endif
</div>
