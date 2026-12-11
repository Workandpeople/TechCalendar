<?php

use App\Models\User;
use App\Services\Crm\DossierBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['crm.v2_enabled' => true]);
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
});

it('sends a saved planning link to the first password form without loading CRM bookings', function () {
    $planner = User::factory()->create(['role' => 1, 'admin' => false, 'must_change_password' => true]);
    $this->mock(DossierBooking::class)->shouldNotReceive('pending');
    $this->actingAs($planner)->get(route('planner.dashboard'))->assertRedirect(route('profile'));
    $this->get(route('dashboard'))->assertRedirect(route('profile'));
    expect($planner->fresh()->must_change_password)->toBeTrue();
});

it('requires a new password before following the intended planning page and restores normal access afterwards', function () {
    $planner = User::factory()->create(['role' => 1, 'admin' => false, 'must_change_password' => true, 'password' => 'Temporary-Test-123']);
    $this->withSession(['url.intended' => route('planner.dashboard')])
        ->post(route('login.store'), ['email' => $planner->email, 'password' => 'Temporary-Test-123'])
        ->assertRedirect(route('profile'))->assertSessionMissing('url.intended');
    $this->get(route('profile'))->assertOk()->assertSee('Changement de mot de passe requis');

    $this->from(route('profile'))->post(route('account.first-password.update'), [
        'password' => 'New-Test-Password-123', 'password_confirmation' => 'New-Test-Password-123',
    ])->assertRedirect(route('dashboard'))->assertSessionHasNoErrors();
    expect($planner->fresh()->must_change_password)->toBeFalse();
    $this->get(route('dashboard'))->assertRedirect(route('planner.dashboard'));
    $this->get(route('planner.dashboard'))->assertOk();
});

it('does not open the planning dashboard to technicians even before their first password change', function (bool $pending) {
    $technician = User::factory()->create(['role' => 2, 'admin' => false, 'must_change_password' => $pending]);
    $this->actingAs($technician)->get(route('planner.dashboard'))->assertForbidden();
})->with([false, true]);
