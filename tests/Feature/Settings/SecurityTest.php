<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkey;
use Tests\Support\Browser;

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

it('stays signed in after changing the password, and ends the session of another browser', function (): void {
    $sessions = Browser::useStoredSessions();
    User::factory()->create(['email' => 'sam@example.com']);
    [$laptop, $phone] = [new Browser($this), new Browser($this)];

    foreach ([$laptop, $phone] as $browser) {
        $browser->post('/login', ['email' => 'sam@example.com', 'password' => 'password']);
        // The first call puts the hash of the password in the session.
        $browser->api('/api/v1/me')->assertOk();
    }

    $laptop->post('/settings/password', [
        '_method' => 'PUT',
        'current_password' => 'password',
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertSessionHasNoErrors();

    $laptop->api('/api/v1/me')->assertOk();
    expect($laptop->isSignedIn())->toBeTrue();

    $phone->api('/api/v1/me')->assertUnauthorized();
    expect($phone->isSignedIn())->toBeFalse();

    File::deleteDirectory($sessions);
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

it('answers the same for the passkey of someone else as for one that does not exist', function (string $confirmed): void {
    $kim = User::factory()->create();
    $theirs = passkeyOf(User::factory()->create());
    $this->actingAs($kim)->withSession($confirmed === 'confirmed' ? ['auth.password_confirmed_at' => Date::now()->getTimestamp()] : []);

    foreach ([$theirs->id, 999999, 'abc', '99999999999999999999'] as $id) {
        $this->deleteJson('/user/passkeys/'.$id)->assertNotFound();
    }

    expect($theirs->fresh())->not->toBeNull();
})->with(['confirmed', 'not confirmed']);

it('deletes an own passkey only after the password is confirmed', function (): void {
    $kim = User::factory()->create();
    $passkey = passkeyOf($kim);

    $this->actingAs($kim)->deleteJson('/user/passkeys/'.$passkey->id)->assertStatus(423);
    expect($passkey->fresh())->not->toBeNull();

    $this->withSession(['auth.password_confirmed_at' => Date::now()->getTimestamp()])
        ->deleteJson('/user/passkeys/'.$passkey->id)
        ->assertSuccessful();
    expect($passkey->fresh())->toBeNull();
});

function passkeyOf(User $user): Passkey
{
    return $user->passkeys()->create(['name' => 'Laptop', 'credential_id' => 'credential-'.$user->id, 'credential' => []]);
}
