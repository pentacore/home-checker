<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\Support\Browser;

/*
 * A new password ends what the old one opened, in every browser but the one it was changed in. The clock runs in these
 * tests, since a session from the same instant as the change counts as one from before it.
 */

const NEW_PASSWORD = 'their-own-Secret-3';

beforeEach(function (): void {
    $this->sessions = Browser::useStoredSessions();
    $this->sam = User::factory()->create(['name' => 'Sam', 'email' => 'sam@example.com']);
});

afterEach(fn (): bool => File::deleteDirectory($this->sessions));

function samSignsIn(mixed $test, bool $remember = false): Browser
{
    $browser = new Browser($test);
    $browser->get('/login');
    $browser->post('/login', ['email' => 'sam@example.com', 'password' => 'password', ...($remember ? ['remember' => 'on'] : [])])->assertRedirect();

    return $browser;
}

function changesPassword(Browser $browser): void
{
    $browser->post('/settings/password', [
        '_method' => 'PUT',
        'current_password' => 'password',
        'password' => NEW_PASSWORD,
        'password_confirmation' => NEW_PASSWORD,
    ])->assertRedirect();
    expect(Hash::check(NEW_PASSWORD, User::query()->where('email', 'sam@example.com')->sole()->password))->toBeTrue();
}

it('sends another browser to the login at its next page', function (): void {
    $laptop = samSignsIn($this);
    $phone = samSignsIn($this);
    expect($phone->isSignedIn())->toBeTrue();

    changesPassword($laptop);

    // No call to the API first.
    $phone->get('/settings/profile')->assertRedirect('/login');
    expect($laptop->isSignedIn())->toBeTrue();
});

it('ends the remember cookie of another browser', function (): void {
    $laptop = samSignsIn($this);
    $phone = samSignsIn($this, remember: true);
    $phone->restart();

    expect($phone->isSignedIn())->toBeTrue();

    changesPassword($laptop);
    $phone->restart();

    expect($phone->isSignedIn())->toBeFalse();
});

it('keeps the browser it was changed in signed in, for pages, the api and forms', function (): void {
    // The check of the token is off in tests; here it is on, as in production.
    $this->app->bind(PreventRequestForgery::class, fn ($app): PreventRequestForgery => new class($app, $app['encrypter']) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });

    $laptop = samSignsIn($this);
    $laptop->api('/api/v1/me')->assertOk();
    $before = clone $laptop;

    changesPassword($laptop);

    // The session as it was, by its id and token.
    $before->post('/logout')->assertStatus(419);
    expect($before->isSignedIn())->toBeFalse();

    // A form of the page that is still open, without a page load in between.
    $laptop->post('/email/verification-notification')->assertRedirect();
    $laptop->api('/api/v1/me')->assertOk();
    expect($laptop->isSignedIn())->toBeTrue();
});

it('leaves nothing under the old session id', function (): void {
    $laptop = samSignsIn($this);
    $laptop->isSignedIn();

    $before = File::files($this->sessions);
    expect($before)->toHaveCount(1);

    changesPassword($laptop);

    expect(File::exists($before[0]->getPathname()))->toBeFalse()
        ->and($laptop->isSignedIn())->toBeTrue();
});

it('comes back by its remember cookie, if it had one', function (bool $remember): void {
    $laptop = samSignsIn($this, $remember);

    changesPassword($laptop);
    $laptop->restart();

    expect($laptop->isSignedIn())->toBe($remember);

    if ($remember) {
        $laptop->api('/api/v1/me')->assertOk();
    }
})->with(['remembered' => true, 'not remembered' => false]);

it('does not remember a browser for a cookie that had ended before', function (): void {
    $laptop = samSignsIn($this, remember: true);
    $this->sam->fresh()->forceFill(['remember_token' => 'another'])->save();

    changesPassword($laptop);
    $laptop->restart();

    expect($laptop->isSignedIn())->toBeFalse();
});

it('changes nothing when the current password is wrong', function (): void {
    $laptop = samSignsIn($this, remember: true);
    $phone = samSignsIn($this);

    $laptop->post('/settings/password', ['_method' => 'PUT', 'current_password' => 'wrong', 'password' => NEW_PASSWORD, 'password_confirmation' => NEW_PASSWORD])->assertRedirect();

    expect(Hash::check('password', $this->sam->fresh()->password))->toBeTrue()
        ->and($phone->isSignedIn())->toBeTrue()
        ->and($laptop->isSignedIn())->toBeTrue()
        ->and($this->sam->fresh()->sessions_revoked_at)->toBeNull();
});

it('ends every session and remember cookie when the password is reset by a link', function (): void {
    $laptop = samSignsIn($this, remember: true);
    $phone = samSignsIn($this);
    $elsewhere = new Browser($this);

    $elsewhere->post('/reset-password', [
        'token' => Password::broker()->createToken($this->sam),
        'email' => 'sam@example.com',
        'password' => NEW_PASSWORD,
        'password_confirmation' => NEW_PASSWORD,
    ])->assertRedirect('/login');

    expect(Hash::check(NEW_PASSWORD, $this->sam->fresh()->password))->toBeTrue()
        ->and($laptop->isSignedIn())->toBeFalse()
        ->and($phone->isSignedIn())->toBeFalse()
        ->and($elsewhere->isSignedIn())->toBeFalse();

    $laptop->restart();
    expect($laptop->isSignedIn())->toBeFalse();
});

it('leaves the api tokens', function (): void {
    $token = $this->sam->createToken('Claude', ['read'])->plainTextToken;

    changesPassword(samSignsIn($this));

    resolve('auth')->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/me')->assertOk();
});
