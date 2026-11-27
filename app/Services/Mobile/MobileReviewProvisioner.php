<?php

namespace App\Services\Mobile;

use App\Models\User;
use App\Services\ApplicationSettings;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MobileReviewProvisioner
{
    public function apply(array $account): User
    {
        if (($account['email'] ?? null) !== 'techcalendar-review@geniuscontrole.invalid'
            || ! preg_match('/^\$2[aby]\$12\$[.\/A-Za-z0-9]{53}$/D', $account['password_hash'] ?? '')) {
            throw new RuntimeException('mobile.invalid_review_identity');
        }

        return DB::transaction(function () use ($account): User {
            $user = User::withTrashed()->where('email', $account['email'])->lockForUpdate()->first();
            if ($user && ($user->trashed() || $user->isExternal() || $user->role !== 2 || $user->admin
                || $user->id !== (int) config('crm.mobile_review_user_id') || ! hash_equals($user->password, $account['password_hash']))) {
                throw new RuntimeException('mobile.review_identity_conflict');
            }
            $user ??= User::forceCreate(['first_name' => 'Demonstration', 'last_name' => 'Tech Calendar', 'email' => $account['email'],
                'password' => $account['password_hash'], 'role' => 2, 'admin' => false, 'must_change_password' => false,
                'notification_mail_enabled' => false, 'notification_push_enabled' => false]);
            app(ApplicationSettings::class)->update(['crm.mobile_review_user_id' => $user->id], null);

            return $user;
        });
    }
}
