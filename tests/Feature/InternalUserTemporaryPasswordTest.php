<?php

use App\Mail\UserCreatedCredentialsMail;
use App\Models\User;
use App\Services\CompleteFirstPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
});

it('creates an internal account with a temporary password and no email', function (bool $admin) {
    $actor = User::factory()->create(['role' => 0, 'admin' => $admin]);
    $area = $admin ? 'admin' : 'manager';
    $data = ['first_name' => 'Nouveau', 'last_name' => 'Compte', 'email' => 'nouveau@cofrac.invalid',
        'role' => 1, 'admin' => false, 'password' => 'Temporary-Test-123'];
    $this->actingAs($actor)->get(route($area.'.users'))->assertOk()
        ->assertSee('Mot de passe temporaire (facultatif)');
    $this->post(route($area.'.users.store'), $data)->assertRedirect(route($area.'.users'))
        ->assertSessionHasNoErrors()->assertSessionMissing('_old_input.password');
    $user = User::query()->where('email', $data['email'])->sole();
    expect($user->must_change_password)->toBeTrue()
        ->and(Hash::check($data['password'], $user->password))->toBeTrue()
        ->and($user->admin)->toBeFalse();
    Mail::assertNothingSent();
})->with([true, false]);

it('preserves automatic credentials by email when the field is omitted', function () {
    $this->actingAs(User::factory()->create(['admin' => true]))->post(route('admin.users.store'), [
        'first_name' => 'Nouveau', 'last_name' => 'Compte', 'email' => 'boite@example.com', 'role' => 1, 'admin' => false,
    ])->assertSessionHasNoErrors();
    Mail::assertSent(UserCreatedCredentialsMail::class, fn ($mail) => $mail->hasTo('boite@example.com'));
    expect(User::query()->where('email', 'boite@example.com')->sole()->must_change_password)->toBeTrue();
});

it('does not store or re-display an invalid temporary password', function (string $password) {
    $this->actingAs(User::factory()->create(['admin' => true]))->from(route('admin.users'))->post(route('admin.users.store'), [
        'first_name' => 'Nouveau', 'last_name' => 'Compte', 'email' => 'nouveau@cofrac.invalid', 'role' => 1, 'admin' => false,
        'password' => $password,
    ])->assertRedirect(route('admin.users'))->assertSessionHasErrors('password')->assertSessionMissing('_old_input.password');
    $this->assertDatabaseMissing('users', ['email' => 'nouveau@cofrac.invalid']);
    Mail::assertNothingSent();
})->with(['1234', "ValidTest123\0", 'AZtest123'.str_repeat('é', 34)]);

it('requires a new password before any admin reads or writes', function () {
    $user = User::factory()->create(['admin' => true, 'password' => 'Temporary-Test-123', 'must_change_password' => true]);
    $this->actingAs($user)->get(route('admin.dashboard'))->assertRedirect(route('profile'));
    $this->get(route('admin.users'))->assertForbidden();
    $this->post(route('admin.dashboard.logs.clear'))->assertForbidden();
    $this->get(route('profile'))->assertOk()->assertSee('Changement de mot de passe requis');

    $this->from(route('profile'))->post(route('account.first-password.update'), [
        'password' => 'Temporary-Test-123', 'password_confirmation' => 'Temporary-Test-123',
    ])->assertSessionHasErrors('password');
    expect($user->fresh()->must_change_password)->toBeTrue();

    $this->post(route('account.first-password.update'), [
        'password' => 'Replacement-Test-123', 'password_confirmation' => 'Replacement-Test-123',
    ])->assertRedirect(route('dashboard'));
    $this->get(route('admin.users'))->assertOk();
    expect(Hash::check('Temporary-Test-123', $user->fresh()->password))->toBeFalse();
});

it('invalidates a second web session that was authenticated with the temporary password', function () {
    $user = User::factory()->create(['admin' => true, 'password' => 'Temporary-Test-123', 'must_change_password' => true]);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'Temporary-Test-123'])
        ->assertRedirect(route('profile'))->assertSessionHas('internal_first_password_pending', true);

    app(CompleteFirstPassword::class)->change($user, 'Replacement-Test-123');
    Auth::forgetGuards();
    $this->get(route('admin.users'))->assertRedirect(route('login'));
    $this->assertGuest();
});
