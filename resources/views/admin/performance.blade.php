<x-layouts.app>
    <div class="space-y-6">
        <x-workspace-heading title="Télémétrie" eyebrow="Administration"
            description="Repérez les pages et appels qui ralentissent le CRM, sans rejouer les actions métier.">
            @if ($report['active'] ?? false)
                <form method="POST" action="{{ route('admin.performance.stop') }}">
                    @csrf
                    @method('DELETE')
                    <button class="gc-btn-secondary">Arrêter la capture</button>
                </form>
            @else
                <form method="POST" action="{{ route('admin.performance.start') }}">
                    @csrf
                    <button class="gc-btn-primary">Démarrer une capture</button>
                </form>
            @endif
        </x-workspace-heading>

        @if (session('status'))<p class="gc-card p-4 text-sm" role="status">{{ session('status') }}</p>@endif
        @error('capture')<p class="gc-card p-4 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror

        <section class="gc-card space-y-3 p-5">
            <h2 class="text-lg font-semibold">Mesures des requêtes réelles</h2>
            <p class="text-sm text-slate-600">
                Pendant {{ \App\Services\RequestPerformanceCapture::MINUTES }} minutes, ouvrez le CRM dans un autre onglet et reproduisez le parcours lent, ou laissez les équipes travailler.
                Les appels qui passent par Laravel sont mesurés. Aucun contenu, paramètre ni identifiant utilisateur n’est enregistré.
                Seule la dernière capture est conservée.
            </p>
            @if ($report)
                <div class="flex flex-wrap items-center gap-3">
                    <span class="gc-dossier-status" data-tone="{{ $report['active'] ? 'green' : 'slate' }}">{{ $report['active'] ? 'En cours' : 'Terminée' }}</span>
                    <p class="text-sm">
                        Démarrée le {{ \Illuminate\Support\Carbon::createFromTimestamp($report['started_at'], config('app.timezone'))->format('d/m/Y à H:i:s') }}
                        · {{ $report['total'] }} appel(s) mesuré(s)
                    </p>
                    <a class="gc-btn-secondary" href="{{ route('admin.performance.index') }}">Actualiser les résultats</a>
                </div>
                @if ($report['full'])
                    <p class="text-sm text-amber-800">Plafond de capture atteint. Les mesures déjà enregistrées sont conservées.</p>
                @endif
            @endif

            @if ($report['routes'] ?? [])
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Durées par route">
                    <table class="w-full min-w-[46rem] text-left text-sm">
                        <thead class="border-b border-slate-200 text-slate-600">
                            <tr>
                                @foreach (['Route', 'Format', 'Appels / HTTP', 'Moy.', 'P95', 'Max.', 'Préparation moy.', 'SQL moy.'] as $label)
                                    <th scope="col" class="px-2 py-2">{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            @foreach ($report['routes'] as $row)
                                <tr>
                                    <th scope="row" class="break-all px-2 py-2 font-semibold">{{ $row['method'] }} {{ $row['route'] }}</th>
                                    <td class="px-2 py-2">{{ $row['type'] }}</td>
                                    <td class="px-2 py-2">{{ $row['count'] }} <span class="block text-xs text-slate-600">{{ collect($row['statuses'])->map(fn ($count, $code) => "$code × $count")->implode(', ') }}</span></td>
                                    @foreach (['avg_ms', 'p95_ms', 'max_ms', 'avg_prepare_ms', 'avg_sql_ms'] as $metric)
                                        <td class="whitespace-nowrap px-2 py-2 tabular-nums">{{ $row[$metric] }} ms</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-slate-600">
                    Le P95 classe les routes selon le temps serveur sous lequel se situent 95 % des appels observés. Avec peu d’appels, comparez aussi le maximum et le volume.
                    La préparation précède l’envoi de la réponse ; le SQL couvre les requêtes Laravel. Le temps serveur n’inclut pas la file PHP-FPM, le réseau client ni le rendu dans le navigateur.
                </p>
            @else
                <p class="text-sm text-slate-600">Aucun appel enregistré pour le moment.</p>
            @endif
        </section>

        @if ($report['planning_counters'] ?? [])
            <section class="gc-card space-y-3 p-5">
                <h2 class="text-lg font-semibold">Compteurs du planning par état du cache</h2>
                <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Durées des compteurs par état du cache">
                    <table class="w-full min-w-[49rem] text-left text-sm">
                        <thead class="border-b border-slate-200 text-slate-600">
                            <tr>
                                @foreach (['Compteur / cache', 'Appels', 'Serveur moy. / P95', 'Compteur moy.', 'Hors compteur moy.', 'Étapes du compteur (moy.)'] as $label)
                                    <th scope="col" class="px-2 py-2">{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            @foreach ($report['planning_counters'] as $row)
                                <tr>
                                    <th scope="row" class="px-2 py-2 font-semibold">
                                        {{ $row['route'] === 'planner.book.counts' ? 'RDV à prendre' : 'Signalements / RDV modifiés' }}
                                        <span class="block text-xs font-normal">{{ \App\Services\PlanningCounterPerformance::LABELS[$row['cache']] }}</span>
                                        @if ($row['write_failures'])<span class="block text-xs text-amber-800">Écritures cache échouées : {{ $row['write_failures'] }}</span>@endif
                                    </th>
                                    <td class="px-2 py-2 tabular-nums">{{ $row['count'] }}</td>
                                    <td class="px-2 py-2 tabular-nums">{{ $row['avg_ms'] }} ms <span class="block text-xs">P95 {{ $row['p95_ms'] }} ms</span></td>
                                    <td class="px-2 py-2 tabular-nums">{{ $row['avg_phases']['counter'] }} ms <span class="block text-xs">SQL {{ $row['avg_phases']['counter_sql'] }} ms</span></td>
                                    <td class="px-2 py-2 tabular-nums">{{ $row['avg_outside_ms'] }} ms <span class="block text-xs">SQL {{ $row['avg_outside_sql_ms'] }} ms</span></td>
                                    <td class="px-2 py-2 tabular-nums">
                                        @foreach (['cache_read' => 'Lecture cache', 'cache_write' => 'Écriture cache', 'mar' => 'MAR', 'cofrac' => 'Cofrac', 'lots' => 'Lots', 'global_plus' => 'RDV modifiés Global+', 'incidents' => 'Signalements et facturation'] as $phase => $label)
                                            @if (isset($row['avg_phases'][$phase]))<p>{{ $label }} : {{ $row['avg_phases'][$phase] }} ms</p>@endif
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-slate-600">Appels HTTP 200 uniquement. Le cache mesuré est celui du compteur local. MAR garde son propre cache. « Hors compteur » inclut notamment la session, l’authentification et la limitation de débit.</p>
            </section>
        @endif

        @if ($probes !== [])
            <section class="gc-card space-y-3 p-5" data-performance-probes>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-lg font-semibold">Test rapide de pages clés</h2>
                    <button class="gc-btn-secondary" type="button" data-performance-run disabled hidden>Tester les pages</button>
                </div>
                <p class="text-sm text-slate-600">
                    Passe en lecture seule, une requête à la fois, depuis votre navigateur. Mesure la réception de la réponse HTTP, pas le rendu de la page ni les appels déclenchés ensuite par son interface.
                </p>
                <ul class="divide-y divide-slate-200">
                    @foreach ($probes as [$label, $name, $parameters, $json])
                        <li class="flex flex-wrap justify-between gap-x-4 px-2 py-2 text-sm" data-performance-probe="{{ route($name, $parameters, false) }}" data-probe-json="{{ (int) $json }}">
                            <span>{{ $label }}</span><span class="text-slate-600" data-performance-result>Non testé</span>
                        </li>
                    @endforeach
                </ul>
                <p class="text-sm text-slate-600" role="status" data-performance-status></p>
                <noscript><p class="text-sm">Activez JavaScript pour lancer le test rapide.</p></noscript>
            </section>
            @vite('resources/js/admin-performance.js')
        @endif
    </div>
</x-layouts.app>
