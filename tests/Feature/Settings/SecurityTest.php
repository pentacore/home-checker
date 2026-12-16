<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

it('displays the security page', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);
    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $this->actingAs(User::factory()->create())
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->get('/settings/security')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('settings/Security')
            ->where('canManagePasskeys', true)
            ->where('passkeys', [])
            ->where('canManageTwoFactor', true)
            ->where('twoFactorEnabled', false),
        );
});

it('requires password confirmation for the security page', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $this->actingAs(User::factory()->create())
        ->get('/settings/security')
        ->assertRedirect('/user/confirm-password');
});

it('renders the security page without two factor when the feature is disabled', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    config(['fortify.features' => []]);

    $this->actingAs(User::factory()->create())
        ->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->get('/settings/security')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('settings/Security')
            ->where('canManagePasskeys', false)
            ->where('passkeys', [])
            ->where('canManageTwoFactor', false)
            ->missing('twoFactorEnabled')
            ->missing('requiresConfirmation'),
        );
});

it('updates the password', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from('/settings/security')
        ->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/settings/security');

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
});

it('requires the correct password to update the password', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from('/settings/security')
        ->put('/settings/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
        ->assertSessionHasErrors('current_password')
        ->assertRedirect('/settings/security');
});
