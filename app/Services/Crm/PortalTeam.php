<?php

namespace App\Services\Crm;

use App\Models\User;
use App\Services\UserNameNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PortalTeam
{
    public function __construct(private ClientAccess $access) {}

    public function members(User $actor): Builder
    {
        abort_unless($this->access->allows($actor, 'manage_team'), 403);

        return User::query()->where('portal_parent_id', $actor->id)
            ->where('external_client_id', $actor->external_client_id)
            ->where('role', User::ROLE_EXTERNAL)->where('admin', false);
    }

    public function options(User $actor): array
    {
        abort_unless($this->access->allows($actor, 'manage_team'), 403);

        return [
            'permissions' => array_intersect_key(array_diff_key(ClientAccess::PERMISSIONS, ['manage_team' => true]),
                array_filter($this->access->permissions($actor), fn ($value) => $value === true)),
            'categories' => array_intersect_key(PortalCategoryAccess::catalogue(), array_flip($this->access->categoryKeys($actor))),
        ];
    }

    public function save(User $actor, array $data, ?int $id = null): void
    {
        $data = UserNameNormalizer::normalizePayload($data);
        try {
            DB::transaction(function () use ($actor, $data, $id): void {
                $owner = User::query()->lockForUpdate()->findOrFail($actor->id);
                $members = $this->members($owner);
                $member = $id === null ? new User : $members->lockForUpdate()->findOrFail($id);
                $options = $this->options($owner);
                $categories = $data['categories'] ?? [];
                $permissions = $data['permissions'] ?? [];
                if (array_diff($categories, array_keys($options['categories'])) || array_diff_key($permissions, $options['permissions'])) {
                    throw ValidationException::withMessages(['permissions' => 'Vos droits ont changé. Actualisez la page.']);
                }
                $grants = array_map(fn ($value) => (bool) $value, $permissions);
                if (ClientAccess::withDependencies($grants) !== $grants) {
                    throw ValidationException::withMessages(['permissions' => 'Activez aussi la consultation correspondante : documents pour les rapports et les dépôts, rapports pour le téléchargement, lots pour les demandes, commentaires pour les échanges.']);
                }

                $enabled = (bool) $data['portal_enabled'];
                $member->forceFill([
                    'first_name' => $data['first_name'], 'last_name' => $data['last_name'],
                    'portal_enabled' => $enabled, 'portal_permissions' => $grants,
                    'portal_allowed_categories' => array_values($categories),
                ]);
                if (! $member->exists) {
                    $member->forceFill([
                        'email' => $data['email'], 'external_client_id' => $owner->external_client_id,
                        'portal_parent_id' => $owner->id, 'role' => User::ROLE_EXTERNAL, 'admin' => false,
                        'notification_mail_enabled' => false, 'notification_push_enabled' => false,
                    ]);
                }
                if (filled($data['password'] ?? null)) {
                    $member->forceFill(['password' => $data['password'], 'must_change_password' => true]);
                }
                if (! $enabled || $member->isDirty('password')) {
                    $member->setRememberToken(Str::random(60));
                    if ($member->exists) {
                        DB::table('sessions')->where('user_id', $member->id)->delete();
                        DB::table(config('auth.passwords.users.table'))->where('email', $member->email)->delete();
                    }
                }
                $member->save();
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'Cette adresse ne peut pas être utilisée.']);
        }
    }
}
