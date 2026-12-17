<x-layouts.app>
    @php
        $selection = session()->hasOldInput() ? (array) old('categories', []) : ($member?->portal_allowed_categories ?? []);
        $grants = session()->hasOldInput() ? (array) old('permissions', []) : ($member?->portal_permissions ?? []);
    @endphp
    <div class="mx-auto max-w-4xl space-y-5">
        <a class="gc-link" href="{{ route('client.team.index') }}">Retour à mon équipe</a>
        <x-workspace-heading :title="$member ? 'Gérer l’accès de '.$member->full_name : 'Ajouter un collaborateur'" :eyebrow="auth()->user()->externalClient->name"
            description="Vous pouvez uniquement partager vos propres droits. Les collaborateurs ne peuvent pas créer d’autres accès." />
        @include('client.notice')
        <form class="space-y-5" method="POST" action="{{ $member ? route('client.team.update', $member) : route('client.team.store') }}">
            @csrf
            @if ($member) @method('PUT') @endif
            <section class="gc-card space-y-4 p-5">
                <h2 class="gc-workspace-section-title"><x-nav-icon name="users" /> Connexion</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach (['first_name' => 'Prénom', 'last_name' => 'Nom'] as $field => $label)
                        <div><label class="gc-label" for="{{ $field }}">{{ $label }}</label><input class="gc-input" id="{{ $field }}" name="{{ $field }}" required maxlength="120" value="{{ old($field, $member?->$field) }}"></div>
                    @endforeach
                    <div><label class="gc-label" for="email">E-mail de connexion</label>
                        <input class="gc-input" id="email" type="email" name="email" maxlength="190" value="{{ $member?->email ?? old('email') }}" @disabled($member) @required(!$member)>
                    </div>
                    <div><label class="gc-label" for="portal_enabled">Accès</label>
                        <select class="gc-input" name="portal_enabled" id="portal_enabled">
                            <option value="1" @selected(old('portal_enabled', $member?->portal_enabled ?? true))>Actif</option>
                            <option value="0" @selected(!old('portal_enabled', $member?->portal_enabled ?? true))>Désactivé</option>
                        </select>
                    </div>
                    <div><label class="gc-label" for="password">{{ $member ? 'Nouveau mot de passe temporaire (facultatif)' : 'Mot de passe temporaire' }}</label>
                        <input class="gc-input" id="password" type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" @required(!$member)>
                    </div>
                    <div><label class="gc-label" for="password_confirmation">Confirmation</label>
                        <input class="gc-input" id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" minlength="12" maxlength="72" @required(!$member)>
                    </div>
                </div>
                <p class="text-sm text-slate-600">12 caractères minimum. Transmettez ce mot de passe séparément : aucun e-mail automatique ne sera envoyé. Il sera à changer à la prochaine connexion.</p>
            </section>
            <section class="gc-card space-y-3 p-5">
                <h2 class="gc-workspace-section-title"><x-nav-icon name="dossiers" /> Dossiers accessibles</h2>
                <p class="text-sm text-slate-600">Cochez les catégories à partager. Un dossier qui contient aussi une prestation non autorisée reste masqué.</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    @forelse ($categories as $key => $category)
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" class="gc-check" name="categories[]" value="{{ $key }}" @checked(in_array($key, $selection, true))>{{ $category['label'] }}</label>
                    @empty
                        <p class="text-sm text-amber-800">Aucune catégorie n’est accessible à votre organisation.</p>
                    @endforelse
                </div>
            </section>
            <section class="gc-card space-y-3 p-5">
                <h2 class="gc-workspace-section-title"><x-nav-icon name="lock" /> Actions autorisées</h2>
                <p class="text-sm text-slate-600">Sans action cochée, seuls les dossiers sélectionnés sont consultables. Pour partager un rapport, activez aussi les documents. Le téléchargement nécessite la consultation du rapport.</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach ($permissions as $key => $label)
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" class="gc-check" name="permissions[{{ $key }}]" value="1" @checked(($grants[$key] ?? false) == 1)>{{ $label }}</label>
                    @endforeach
                </div>
            </section>
            <footer class="flex flex-wrap justify-end gap-3">
                <a class="gc-btn-secondary" href="{{ route('client.team.index') }}">Annuler</a>
                <button class="gc-btn-primary">{{ $member ? 'Enregistrer les modifications' : 'Créer l’accès' }}</button>
            </footer>
        </form>
    </div>
</x-layouts.app>
