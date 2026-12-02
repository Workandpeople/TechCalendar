<x-layouts.app>
    <div class="mx-auto max-w-6xl space-y-4">
        <x-workspace-heading title="Synthèse du lot" :eyebrow="$lot->name" description="Document interne, distinct du fichier utilisé pour importer les lignes.">
            @if ($available)
                <a class="gc-btn-secondary" href="{{ route('manager.lots.synthesis.download', $lot) }}"><x-nav-icon name="document" /> Télécharger l’original</a>
            @endif
        </x-workspace-heading>
        @if (session('status'))<p role="status" class="rounded-lg bg-green-50 p-3 text-green-900">{{ session('status') }}</p>@endif
        @if ($available)
            <section class="gc-card space-y-3 p-4" aria-label="Aperçu de la synthèse">
                <p class="break-all font-semibold">{{ $synthesis['name'] }}</p>
                @if (count($spreadsheet['sheets'] ?? []) > 1)
                    <nav class="flex flex-wrap gap-2" aria-label="Feuilles Excel">
                        @foreach ($spreadsheet['sheets'] as $index => $label)
                            <a class="{{ $index === $spreadsheet['sheet'] ? 'gc-btn-primary' : 'gc-btn-secondary' }}" href="{{ route('manager.lots.synthesis.show', ['lot' => $lot, 'sheet' => $index]) }}" @if ($index === $spreadsheet['sheet']) aria-current="page" @endif>{{ $label }}</a>
                        @endforeach
                    </nav>
                @endif
                @if (! empty($spreadsheet['rows']))
                    <p class="text-sm text-slate-600">Aperçu des 120 premières lignes et 32 premières colonnes, sans mise en forme. Télécharge l’original pour consulter le fichier complet.</p>
                    @php($columns = max(1, max(array_map(fn ($row) => $row ? max(array_keys($row)) + 1 : 0, $spreadsheet['rows']))))
                    <div class="max-h-[55dvh] overflow-auto rounded-lg border" tabindex="0" aria-label="Cellules de la synthèse">
                        <table class="w-full border-collapse text-sm">
                            <tbody>
                                @foreach ($spreadsheet['rows'] as $row)
                                    <tr>
                                        <th scope="row" class="border bg-slate-50 p-2 text-right text-slate-600">{{ $loop->iteration }}</th>
                                        @for ($column = 0; $column < $columns; $column++)
                                            <td class="whitespace-pre-wrap border p-2">{{ $row[$column] ?? '' }}</td>
                                        @endfor
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @elseif ($synthesis['format'] === 'pdf')
                    <iframe class="h-[55dvh] w-full rounded-lg border" title="Synthèse PDF" src="{{ route('manager.lots.synthesis.download', ['lot' => $lot, 'inline' => 1]) }}"></iframe>
                @else
                    <p class="text-sm text-slate-600">Aperçu indisponible pour ce fichier. Télécharge l’original pour le consulter.</p>
                @endif
            </section>
        @else
            <p class="gc-card p-4">{{ $synthesis ? 'Le fichier de synthèse est introuvable. Tu peux déposer un nouveau fichier.' : 'Aucune synthèse n’a été jointe à ce lot.' }}</p>
        @endif
        <form class="gc-card space-y-3 p-4" method="POST" action="{{ route('manager.lots.synthesis.store', $lot) }}" enctype="multipart/form-data">
            @csrf
            <label class="gc-label" for="lot_synthesis_upload">{{ $available ? 'Remplacer la synthèse' : 'Ajouter une synthèse' }}</label>
            <input id="lot_synthesis_upload" class="gc-input" type="file" name="synthesis" accept=".xlsx,.xls,.csv,.pdf" required>
            <p class="text-sm text-slate-600">Excel, CSV ou PDF. 10 Mo maximum.</p>
            @error('synthesis') <p role="alert" class="text-sm text-red-800">{{ $message }}</p> @enderror
            <button type="submit" class="gc-btn-primary">Enregistrer la synthèse</button>
        </form>
        <a class="gc-link" href="{{ route('manager.lots.show', $lot) }}" target="_top">Retour au lot</a>
    </div>
</x-layouts.app>
