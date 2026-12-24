<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberLinks;
use App\Households\MemberManager;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Validated;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\Browser;
use Tests\Support\SoftwarePasskey;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    $this->sessions = Browser::useStoredSessions();

    $this->household = Household::factory()->create();
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->kim = User::factory()->inHousehold($this->household)->notContributing()->create(['name' => 'Kim', 'email' => 'kim@example.com']);
});

afterEach(fn (): bool => File::deleteDirectory($this->sessions));

function deactivateKim(mixed $test): void
{
    resolve(MemberManager::class)->deactivate($test->sam, $test->kim, CarbonImmutable::parse('2026-12-01'));
    // A request later, not in the same frozen instant.
    $test->travel(1)->minutes();
}

function reactivateKim(mixed $test): void
{
    resolve(MemberManager::class)->reactivate($test->sam, $test->kim);
    $test->travel(1)->minutes();
}

function signIn(Browser $browser, bool $remember = false): Browser
{
    $browser->post('/login', ['email' => 'kim@example.com', 'password' => 'password', ...($remember ? ['remember' => 'on'] : [])]);

    return $browser;
}

/**
 * The user of a bearer token on the API and the MCP server alike, or null when both refuse it.
 */
function tokenIsAccepted(mixed $test, string $token): bool
{
    resolve('auth')->forgetGuards();
    $api = $test->withToken($token)->getJson('/api/v1/me')->getStatusCode();
    resolve('auth')->forgetGuards();
    $mcp = $test->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->getStatusCode();
    resolve('auth')->forgetGuards();

    expect($mcp)->toBe($api);

    return $api === 200;
}

/**
 * Each way in: what the person did while they were active, returning the last step, which says whether it let them in.
 *
 * @return array<string, array{Closure(mixed): Closure(): bool}>
 */
function waysIn(): array
{
    return [
        'password' => [fn (mixed $test): Closure => fn (): bool => signIn(new Browser($test))->isSignedIn()],
        'passkey' => [function (mixed $test): Closure {
            $passkey = SoftwarePasskey::registerFor($test->kim);
            $browser = new Browser($test);

            return function () use ($passkey, $browser): bool {
                $options = $browser->get('/passkeys/login/options')->json('options');
                $browser->post('/passkeys/login', ['credential' => $passkey->answer($options)]);

                return $browser->isSignedIn();
            };
        }],
        'two factor challenge with a code' => [function (mixed $test): Closure {
            $secret = new Google2FA()->generateSecretKey();
            $test->kim->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()])->save();
            // The password is given while the person is active; the code comes later.
            $browser = signIn(new Browser($test));

            return function () use ($browser, $secret): bool {
                $browser->post('/two-factor-challenge', ['code' => new Google2FA()->getCurrentOtp($secret)]);

                return $browser->isSignedIn();
            };
        }],
        'two factor challenge with a recovery code' => [function (mixed $test): Closure {
            $test->kim->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["recovery-code-1"]'), 'two_factor_confirmed_at' => now()])->save();
            $browser = signIn(new Browser($test));

            return function () use ($browser): bool {
                $browser->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-1']);

                return $browser->isSignedIn();
            };
        }],
        'remember cookie' => [function (mixed $test): Closure {
            $browser = signIn(new Browser($test), remember: true);
            $browser->restart();

            return $browser->isSignedIn(...);
        }],
        'session' => [function (mixed $test): Closure {
            $browser = signIn(new Browser($test));

            return $browser->isSignedIn(...);
        }],
        'session on the api' => [function (mixed $test): Closure {
            $browser = signIn(new Browser($test));

            return fn (): bool => $browser->api('/api/v1/me')->getStatusCode() === 200;
        }],
        'token' => [function (mixed $test): Closure {
            $token = $test->kim->createToken('t', ['read'])->plainTextToken;

            return fn (): bool => tokenIsAccepted($test, $token);
        }],
        'reset link' => [function (mixed $test): Closure {
            $token = Password::broker()->createToken($test->kim);

            return function () use ($test, $token): bool {
                new Browser($test)->post('/reset-password', ['token' => $token, 'email' => 'kim@example.com', 'password' => 'a-new-Secret-1', 'password_confirmation' => 'a-new-Secret-1']);

                return Hash::check('a-new-Secret-1', (string) $test->kim->fresh()->password);
            };
        }],
        'one-time link' => [function (mixed $test): Closure {
            $token = resolve(MemberLinks::class)->create($test->sam, $test->kim);

            return function () use ($test, $token): bool {
                new Browser($test)->post(route('member-links.store', $token), ['password' => 'a-new-Secret-1', 'password_confirmation' => 'a-new-Secret-1']);

                return Hash::check('a-new-Secret-1', (string) $test->kim->fresh()->password);
            };
        }],
    ];
}

dataset('ways in', fn (): array => waysIn());

// What was handed out or begun before a deactivation. A password, a passkey and a second factor are the person's own and work again.
dataset('ways in that end for good', fn (): array => Arr::only(waysIn(), ['two factor challenge with a code', 'two factor challenge with a recovery code', 'remember cookie', 'session', 'session on the api', 'token', 'reset link', 'one-time link']));

it('lets an active member in', function (Closure $prepare): void {
    $enter = $prepare($this);

    expect($enter())->toBeTrue();
})->with('ways in');

it('refuses a deactivated member by password, passkey, two factor challenge, remember cookie, session, token, reset link and one-time link', function (Closure $prepare): void {
    $enter = $prepare($this);
    // The column alone, so that each way refuses by itself and not because its token or cookie is gone.
    $this->kim->forceFill(['deactivated_at' => now()])->save();

    expect($enter())->toBeFalse();
})->with('ways in');

it('does not revive an old session or token after reactivation', function (Closure $prepare): void {
    $enter = $prepare($this);

    deactivateKim($this);
    reactivateKim($this);

    expect($enter())->toBeFalse();
})->with('ways in that end for good');

it('lets a reactivated member sign in as before and stay signed in', function (): void {
    $passkey = SoftwarePasskey::registerFor($this->kim);
    deactivateKim($this);
    reactivateKim($this);

    $laptop = signIn(new Browser($this), remember: true);
    expect($laptop->isSignedIn())->toBeTrue();
    $laptop->restart();
    expect($laptop->isSignedIn())->toBeTrue();

    $phone = new Browser($this);
    $phone->post('/passkeys/login', ['credential' => $passkey->answer($phone->get('/passkeys/login/options')->json('options'))]);

    expect($phone->isSignedIn())->toBeTrue()
        ->and($phone->api('/api/v1/me')->getStatusCode())->toBe(200);
});

it('leaves sessions from before the upgrade signed in', function (): void {
    $browser = signIn(new Browser($this));
    removeSignInStamps($this->sessions);

    expect($browser->isSignedIn())->toBeTrue()
        ->and($browser->api('/api/v1/me')->getStatusCode())->toBe(200);
});

it('ends a session from before the upgrade once the sessions are revoked', function (): void {
    $browser = signIn(new Browser($this));
    removeSignInStamps($this->sessions);
    $this->kim->forceFill(['sessions_revoked_at' => now()->subYear()])->save();

    expect($browser->isSignedIn())->toBeFalse();
});

it('tells sign ins just before and just after the revocation apart within one second', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00.400000'));
    $before = signIn(new Browser($this));

    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00.400001'));
    $this->kim->forceFill(['sessions_revoked_at' => now()])->save();
    $same = signIn(new Browser($this));

    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00.400002'));
    $after = signIn(new Browser($this));

    expect($this->kim->fresh()->sessions_revoked_at->format('Y-m-d H:i:s.u'))->toBe('2026-12-17 10:00:00.400001')
        ->and($before->isSignedIn())->toBeFalse()
        // In doubt the session ends: signing in again costs little.
        ->and($same->isSignedIn())->toBeFalse()
        ->and($after->isSignedIn())->toBeTrue();
});

it('compares instants also in the hour that comes twice in autumn', function (): void {
    // 02:30 summer time, an hour before 02:30 winter time. A year that is over: the session files expire by the real clock.
    $this->travelTo(CarbonImmutable::parse('2026-10-25T00:30:00Z')->setTimezone('Europe/Stockholm'));
    $before = signIn(new Browser($this));
    $this->travelTo(CarbonImmutable::parse('2026-10-25T00:40:00Z')->setTimezone('Europe/Stockholm'));
    expect($before->isSignedIn())->toBeTrue();
    resolve(MemberManager::class)->deactivate($this->sam, $this->kim, CarbonImmutable::parse('2026-10-01'));
    resolve(MemberManager::class)->reactivate($this->sam, $this->kim);
    $this->travelTo(CarbonImmutable::parse('2026-10-25T01:10:00Z')->setTimezone('Europe/Stockholm'));
    $after = signIn(new Browser($this));

    expect($this->kim->fresh()->sessions_revoked_at->getTimestamp())->toBe(CarbonImmutable::parse('2026-10-25T00:40:00Z')->getTimestamp())
        ->and($before->isSignedIn())->toBeFalse()
        ->and($after->isSignedIn())->toBeTrue();
});

it('ends only the sessions of the person, and keeps their other remember cookies', function (): void {
    $sam = new Browser($this);
    $sam->post('/login', ['email' => $this->sam->email, 'password' => 'password']);

    $old = signIn(new Browser($this));
    deactivateKim($this);
    reactivateKim($this);
    $new = signIn(new Browser($this), remember: true);

    expect($old->isSignedIn())->toBeFalse();
    $new->restart();

    expect($new->isSignedIn())->toBeTrue()
        ->and($sam->isSignedIn())->toBeTrue();
});

it('does not let a sign in that was under way when the member was deactivated count after reactivation', function (?string $rememberToken): void {
    // Without a token of their own yet, the sign-in writes one after the deactivation has set its own.
    $this->kim->forceFill(['remember_token' => $rememberToken])->save();
    $waited = false;
    DB::listen(function (QueryExecuted $query) use (&$waited): void {
        $waited = $waited || str_ends_with($query->sql, 'for share');
    });
    // Between the check of the password and the end of the sign-in, the member is deactivated.
    Event::listen(Validated::class, fn () => deactivateKim($this));
    $browser = signIn(new Browser($this), remember: true);
    Event::forget(Validated::class);
    $restarted = clone $browser;
    $restarted->restart();
    reactivateKim($this);

    expect($waited)->toBeTrue('the sign-in does not wait for a deactivation under way')
        ->and($browser->isSignedIn())->toBeFalse()
        ->and($restarted->isSignedIn())->toBeFalse();
})->with(['with a remember token' => 'a-remember-token', 'without one' => null]);

it('goes on with a two factor challenge from before there was a time of its start', function (): void {
    $this->kim->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["recovery-code-1"]'), 'two_factor_confirmed_at' => now()])->save();
    $browser = signIn(new Browser($this));

    foreach (File::files($this->sessions) as $file) {
        $session = json_decode($file->getContents(), true);
        unset($session['login']['started_at']);
        File::put($file->getPathname(), (string) json_encode($session));
    }

    $browser->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-1']);

    expect($browser->isSignedIn())->toBeTrue();
});

it('takes a two factor challenge that starts after the reactivation', function (): void {
    $this->kim->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["recovery-code-1"]'), 'two_factor_confirmed_at' => now()])->save();
    deactivateKim($this);
    reactivateKim($this);
    $browser = signIn(new Browser($this));
    $browser->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-1']);

    expect($browser->isSignedIn())->toBeTrue();
});

it('answers a deactivated member as it answers a wrong password', function (): void {
    $wrong = new Browser($this)->post('/login', ['email' => 'nobody@example.com', 'password' => 'password'])->assertRedirect();
    $this->kim->forceFill(['deactivated_at' => now()])->save();
    $browser = new Browser($this);
    $response = $browser->post('/login', ['email' => 'kim@example.com', 'password' => 'password']);

    expect($response->headers->get('Location'))->toBe($wrong->headers->get('Location'))
        ->and($response->getStatusCode())->toBe($wrong->getStatusCode());
});

it('checks the revocation before anything asks who is signed in', function (): void {
    $browser = signIn(new Browser($this));
    $this->kim->forceFill(['sessions_revoked_at' => now()->addSecond()])->save();

    $browser->get('/dashboard')->assertRedirect('/login');
    expect($browser->api('/api/v1/me')->getStatusCode())->toBe(401);
});

/**
 * Makes the stored sessions look as those of 1.2.0, which had no time of sign-in.
 */
function removeSignInStamps(string $directory): void
{
    foreach (File::files($directory) as $file) {
        $session = json_decode($file->getContents(), true);
        expect($session)->toBeArray();
        unset($session['signed_in_at']);
        File::put($file->getPathname(), (string) json_encode($session));
    }
}
