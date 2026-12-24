<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberLinks;
use App\Households\MemberRole;
use App\Models\User;
use Illuminate\Support\Facades\File;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\Browser;
use Tests\Support\SoftwarePasskey;

/*
 * Where someone lands after signing in or confirming the password: the page they asked for, unless their role closes it.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    $this->sessions = Browser::useStoredSessions();

    $this->household = Household::factory()->create();
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'email' => 'sam@example.com']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->create(['name' => 'Kim', 'email' => 'kim@example.com']);
});

afterEach(fn (): bool => File::deleteDirectory($this->sessions));

/**
 * A guest who was sent to the login page from the page they asked for.
 */
function guestFrom(mixed $test, string $path): Browser
{
    $browser = new Browser($test);
    $browser->get($path)->assertRedirect('/login');

    return $browser;
}

it('lands a contributor on the home page when they asked for a page of managers', function (string $path): void {
    $browser = guestFrom($this, $path);

    $browser->post('/login', ['email' => 'kim@example.com', 'password' => 'password'])->assertRedirect('/dashboard');
    $browser->get('/dashboard')->assertOk();
})->with(['/costs', '/months/2026-12', '/invoices/999999', '/settings/household', '/settings/members', '/statistics?tab=items']);

it('lands a contributor on the page they asked for when it is open to them', function (string $path): void {
    $browser = guestFrom($this, $path);

    $browser->post('/login', ['email' => 'kim@example.com', 'password' => 'password'])->assertRedirect($path);
    $browser->get($path)->assertOk();
})->with(['/ledger', '/settings/profile', '/dashboard']);

it('lands a manager on the page they asked for', function (): void {
    guestFrom($this, '/statistics?tab=items')
        ->post('/login', ['email' => 'sam@example.com', 'password' => 'password'])
        ->assertRedirect('/statistics?tab=items');
});

it('lands a contributor on the home page after a passkey and after a two factor code', function (): void {
    $passkey = SoftwarePasskey::registerFor($this->kim);
    $browser = guestFrom($this, '/costs');
    $browser->post('/passkeys/login', ['credential' => $passkey->answer($browser->get('/passkeys/login/options')->json('options'))])
        ->assertRedirect('/dashboard');

    $secret = new Google2FA()->generateSecretKey();
    $this->kim->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
    $browser = guestFrom($this, '/costs');
    $browser->post('/login', ['email' => 'kim@example.com', 'password' => 'password'])->assertRedirect('/two-factor-challenge');
    $browser->post('/two-factor-challenge', ['code' => new Google2FA()->getCurrentOtp($secret)])->assertRedirect('/dashboard');
});

it('lands a contributor on the home page after a one-time link, whatever was asked for before', function (): void {
    $browser = guestFrom($this, '/costs');
    $token = resolve(MemberLinks::class)->create($this->sam, $this->kim);
    $this->travel(1)->minutes();

    $browser->post('/join/'.$token, ['password' => 'A-chosen-Secret-1', 'password_confirmation' => 'A-chosen-Secret-1'])->assertRedirect('/login');
    $this->travel(1)->minutes();
    $browser->post('/login', ['email' => 'kim@example.com', 'password' => 'A-chosen-Secret-1'])->assertRedirect('/dashboard');
    $browser->get('/dashboard')->assertOk();
});

it('lands a contributor on an open page after confirming the password', function (): void {
    $browser = new Browser($this);
    $browser->post('/login', ['email' => 'kim@example.com', 'password' => 'password']);
    $browser->get('/settings/api-tokens')->assertRedirect('/user/confirm-password');
    $browser->post('/user/confirm-password', ['password' => 'password'])->assertRedirect('/settings/api-tokens');
    $browser->get('/settings/api-tokens')->assertOk();
});

it('lands a manager who is made a contributor on the home page when the page they confirmed for is closed to them', function (): void {
    $this->kim->forceFill(['role' => MemberRole::Manager])->save();
    $browser = new Browser($this);
    $browser->post('/login', ['email' => 'kim@example.com', 'password' => 'password']);
    $browser->get('/settings/members')->assertRedirect('/user/confirm-password');
    $this->kim->forceFill(['role' => MemberRole::Contributor])->save();
    $browser->post('/user/confirm-password', ['password' => 'password'])->assertRedirect('/dashboard');
});
