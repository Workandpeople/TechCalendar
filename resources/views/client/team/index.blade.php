<x-layouts.app>
    <div class="mx-auto max-w-5xl space-y-6">
        <x-workspace-heading title="Mon équipe" :eyebrow="auth()->user()->externalClient->name" description="Chaque collaborateur se connecte avec son adresse et ne voit que les catégories que vous lui attribuez.">
            <a class="gc-btn-primary" href="{{ route('client.team.create') }}"><x-nav-icon name="plus" /> Ajouter un collaborateur</a>
        </x-workspace-heading>
        @include('client.notice')
        <section class="gc-card divide-y divide-slate-200" aria-label="Accès des collaborateurs">
            @forelse ($members as $member)
                <div class="flex flex-wrap items-center gap-4 p-5">
                    <div class="min-w-0 flex-1">
                        <h2 class="break-words font-semibold">{{ $member->full_name }}</h2>
                        <p class="break-all text-sm text-slate-600">{{ $member->email }}</p>
                    </div>
                    <span @class(['rounded-full px-3 py-1 text-xs font-semibold',
                        'bg-slate-100 text-slate-700' => ! $member->portal_enabled,
                        'bg-amber-50 text-amber-800' => $member->portal_enabled && $member->must_change_password,
                        'bg-emerald-50 text-emerald-800' => $member->portal_enabled && ! $member->must_change_password])>
                        {{ ! $member->portal_enabled ? 'Désactivé' : ($member->must_change_password ? 'Mot de passe à changer' : 'Actif') }}
                    </span>
                    <a class="gc-btn-secondary" href="{{ route('client.team.edit', $member) }}" aria-label="Gérer l’accès de {{ $member->full_name }}">Gérer l’accès</a>
                </div>
            @empty
                <div class="p-8 text-center">
                    <h2 class="font-semibold">Aucun collaborateur pour le moment</h2>
                    <p class="mt-2 text-sm text-slate-600">Ajoutez une personne pour partager des dossiers sans communiquer vos identifiants.</p>
                </div>
            @endforelse
        </section>
        {{ $members->links() }}
    </div>
</x-layouts.app>
