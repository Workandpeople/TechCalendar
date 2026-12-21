<div>
    <label class="gc-label" for="status">Statut du lot</label>
    <select id="status" name="status" class="gc-input" data-filter-options>
        @foreach ($lotStatuses as $value => $label)
            <option value="{{ $value }}" @selected(($filters['status'] ?? 'all') === $value)>{{ $label }} ({{ $facets['counts']['status'][$value] ?? 0 }})</option>
        @endforeach
        <option value="all" @selected(($filters['status'] ?? 'all') === 'all')>Tous ({{ array_sum($facets['counts']['status'] ?? []) }})</option>
    </select>
</div>
@foreach (['delegates' => ['Délégataires', 'Tous les délégataires'], 'sheets' => ['Fiches', 'Toutes les fiches']] as $key => [$title, $all])
    <div>
        <label class="gc-label" for="lot-{{ $key }}">{{ $title }}</label>
        <select id="lot-{{ $key }}" name="{{ $key }}[]" multiple size="4" class="gc-input" data-filter-options data-multi-select
            data-selected-label="{{ $key === 'delegates' ? 'délégataires sélectionnés' : 'fiches sélectionnées' }}" data-empty-label="{{ $all }}"
            data-options-label="{{ $title }}" data-search-label="{{ $key === 'delegates' ? 'Rechercher un délégataire' : 'Rechercher une fiche' }}"
            data-no-results-label="Aucun résultat pour cette recherche.">
            @php($chosen = array_flip($filters[$key] ?? []))
            @foreach ($facets['labels'][$key] as $id => $label)
                <option value="{{ $id }}" @selected(isset($chosen[$id]))>{{ $label }} ({{ $facets['counts'][$key][$id] ?? 0 }})</option>
            @endforeach
        </select>
    </div>
@endforeach
