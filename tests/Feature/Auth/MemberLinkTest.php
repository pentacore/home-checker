<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Audit\AuditChannel;
use App\Households\Exceptions\MemberChangeRefused;
use App\Households\Household;
use App\Households\MemberEvent;
use App\Households\MemberLink;
use App\Households\MemberLinks;
use App\Households\MemberManager;
use App\Households\MemberNotice;
use App\Households\MemberRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\Validated;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Tests\Support\Browser;
use Tests\Support\SoftwarePasskey;

const CHOSEN = 'a-new-Secret-1';

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    $this->sessions = Browser::useStoredSessions();

    $this->household = Household::factory()->create(['name' => 'Villa Solsidan']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'email' => 'sam@example.com', 'locale' => 'en']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'email' => 'alex@example.com']);
    $this->kim = User::factory()->inHousehold($this->household)->contributor()->notContributing()->create(['name' => 'Kim', 'email' => 'kim@example.com', 'locale' => 'en']);
    $this->robin = User::factory()->inHousehold($this->household)->contributor()->notContributing()->create(['name' => 'Robin', 'email' => 'robin@example.com']);

    $this->links = resolve(MemberLinks::class);
});

afterEach(fn (): bool => File::deleteDirectory($this->sessions));

function linkForKim(mixed $test): string
{
    $token = $test->links->create($test->sam, $test->kim);
    // The link is used later, not in the same frozen instant.
    $test->travel(1)->minutes();

    return $token;
}

function choosePassword(Browser $browser, string $token, string $password = CHOSEN, ?string $confirmation = null): TestResponse
{
    return $browser->post(route('member-links.store', $token), ['password' => $password, 'password_confirmation' => $confirmation ?? $password]);
}

function logIn(mixed $test, string $password = CHOSEN, bool $remember = false, string $email = 'kim@example.com'): Browser
{
    $browser = new Browser($test);
    $browser->post('/login', ['email' => $email, 'password' => $password, ...($remember ? ['remember' => 'on'] : [])]);

    return $browser;
}

function deactivateLinked(mixed $test): void
{
    resolve(MemberManager::class)->deactivate($test->sam, $test->kim, CarbonImmutable::parse('2026-12-01'));
}

/**
 * Does something in the middle of a request: right after the first query that the pattern matches.
 */
function interrupt(string $pattern, Closure $with): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($pattern, $with, &$done): void {
        if (! $done && preg_match($pattern, $query->sql) === 1) {
            $done = true;
            $with();
        }
    });
}

it('lets the person choose a password and sign in', function (): void {
    $token = linkForKim($this);
    $phone = new Browser($this);

    $phone->get(route('member-links.show', $token))->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page
        ->component('auth/MemberLink')
        ->where('link.token', $token)
        ->where('link.email', 'kim@example.com')
        ->has('link.passwordRules'));
    choosePassword($phone, $token)->assertRedirect(route('login'));
    $this->travel(1)->minutes();

    // Not signed in by the link: the login page follows, and says that it worked.
    $phone->get('/login')->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('status', __('Your password is saved. You can log in with it now.')));
    expect($phone->isSignedIn())->toBeFalse()
        ->and(MemberLink::query()->count())->toBe(0)
        ->and(logIn($this)->isSignedIn())->toBeTrue()
        ->and(logIn($this, 'password')->isSignedIn())->toBeFalse();
});

it('leaves the page after use by a full load, so that the login page has a referrer policy of its own', function (): void {
    $token = linkForKim($this);
    $version = $this->get(route('member-links.show', $token))->viewData('page')['version'];

    $response = $this->post(route('member-links.store', $token), ['password' => CHOSEN, 'password_confirmation' => CHOSEN], ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', route('login'));

    expect($response->getContent().$response->headers)->not->toContain($token);
});

it('shows the same page for a used, expired, replaced, unknown and deactivated link', function (Closure $prepare): void {
    $token = $prepare($this);
    $unknown = new Browser($this)->get(route('member-links.show', 'unknown'))->assertGone()->viewData('page');
    $password = $this->kim->fresh()->password;

    foreach (['GET', 'POST'] as $method) {
        $browser = new Browser($this);
        $response = $method === 'GET' ? $browser->get(route('member-links.show', $token)) : choosePassword($browser, $token);
        $response->assertGone();

        // But for the mark of the sign-in, which is random and another in each browser.
        expect(Arr::except($response->viewData('page')['props'], 'signInMark'))->toEqual(Arr::except($unknown['props'], 'signInMark'))
            ->and($response->viewData('page')['props']['link'])->toBeNull()
            ->and($response->viewData('page')['component'])->toBe('auth/MemberLink');

        // Without the translations, which are the same for everyone and full of words.
        $said = json_encode(Arr::except($response->viewData('page')['props'], 'translations'));

        foreach (['Kim', 'Sam', 'example.com', 'Villa'] as $name) {
            expect($said)->not->toContain($name);
        }
    }

    // Not even a mistake in the form tells that the link was once good.
    choosePassword(new Browser($this), $token, CHOSEN, 'something else')->assertGone();

    expect($this->kim->fresh()->password)->toBe($password);
})->with([
    'used' => [function (mixed $test): string {
        $token = linkForKim($test);
        choosePassword(new Browser($test), $token);

        return $token;
    }],
    'expired' => [function (mixed $test): string {
        $token = linkForKim($test);
        $test->travelTo('2026-12-24 10:00:00');

        return $token;
    }],
    'replaced' => [function (mixed $test): string {
        $token = linkForKim($test);
        linkForKim($test);

        return $token;
    }],
    'unknown' => [fn (mixed $test): string => str_repeat('a', 64)],
    'cut off' => [fn (mixed $test): string => substr(linkForKim($test), 0, 63)],
    'deactivated' => [function (mixed $test): string {
        $token = linkForKim($test);
        // The column alone, so that the page refuses by itself and not because the link is gone.
        $test->kim->forceFill(['deactivated_at' => now()])->save();

        return $token;
    }],
]);

it('works for seven days', function (): void {
    $token = $this->links->create($this->sam, $this->kim);
    $this->travelTo('2026-12-24 09:59:59');

    expect($this->links->find($token)?->user_id)->toBe($this->kim->id)
        ->and($this->links->redeem($token, CHOSEN))->toBeTrue();
});

it('keeps the old password until the link is used', function (): void {
    $browser = logIn($this, 'password');
    $token = linkForKim($this);
    new Browser($this)->get(route('member-links.show', $token))->assertOk();

    expect($browser->isSignedIn())->toBeTrue()
        ->and(logIn($this, 'password')->isSignedIn())->toBeTrue();
});

it('signs out other browsers when used', function (): void {
    $laptop = logIn($this, 'password');
    $phone = logIn($this, 'password', remember: true);
    $sam = logIn($this, 'password', email: 'sam@example.com');
    $token = linkForKim($this);

    choosePassword(new Browser($this), $token);
    $this->travel(1)->minutes();
    $phone->restart();

    expect($laptop->isSignedIn())->toBeFalse()
        ->and($phone->isSignedIn())->toBeFalse()
        ->and($sam->isSignedIn())->toBeTrue();
});

it('ends a sign in with the old password that was under way', function (?string $rememberToken): void {
    $this->kim->forceFill(['remember_token' => $rememberToken])->save();
    $token = linkForKim($this);
    // Between the check of the password and the end of the sign-in, the link is used.
    Event::listen(Validated::class, function () use ($token): void {
        $this->links->redeem($token, CHOSEN);
        $this->travel(1)->minutes();
    });
    $browser = logIn($this, 'password', remember: true);
    Event::forget(Validated::class);
    $restarted = clone $browser;
    $restarted->restart();

    expect($browser->isSignedIn())->toBeFalse()
        ->and($restarted->isSignedIn())->toBeFalse()
        ->and(logIn($this)->isSignedIn())->toBeTrue();
})->with(['with a remember token' => 'a-remember-token', 'without one' => null]);

it('still asks for two factor', function (): void {
    $this->kim->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["recovery-code-1"]'), 'two_factor_confirmed_at' => now()])->save();
    choosePassword(new Browser($this), linkForKim($this));
    $this->travel(1)->minutes();

    $browser = new Browser($this);
    $browser->post('/login', ['email' => 'kim@example.com', 'password' => CHOSEN])->assertRedirect('/two-factor-challenge');
    expect($browser->isSignedIn())->toBeFalse();
    $browser->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-1']);

    expect($browser->isSignedIn())->toBeTrue();
});

it('does not go on with a two factor challenge that the old password started', function (): void {
    $this->kim->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_recovery_codes' => encrypt('["recovery-code-1"]'), 'two_factor_confirmed_at' => now()])->save();
    $browser = logIn($this, 'password');
    choosePassword(new Browser($this), linkForKim($this));
    $this->travel(1)->minutes();
    $browser->post('/two-factor-challenge', ['recovery_code' => 'recovery-code-1']);

    expect($browser->isSignedIn())->toBeFalse();
});

it('ends the reset links and keeps the tokens and passkeys', function (): void {
    $reset = Password::broker()->createToken($this->kim);
    $this->kim->createToken('t', ['read']);
    SoftwarePasskey::registerFor($this->kim);

    $this->links->redeem(linkForKim($this), CHOSEN);

    expect(Password::broker()->tokenExists($this->kim->fresh(), $reset))->toBeFalse()
        ->and($this->kim->tokens()->count())->toBe(1)
        ->and($this->kim->passkeys()->count())->toBe(1);
});

it('never writes the token or link to the audit trail', function (): void {
    $last = (int) Audit::query()->max('id');
    $sam = logIn($this, 'password', email: 'sam@example.com');
    request()->setUserResolver(fn (): User => $this->sam);
    $token = linkForKim($this);
    $hash = MemberLink::query()->sole()->token_hash;
    choosePassword(new Browser($this), $token)->assertRedirect();

    $audits = Audit::query()->where('id', '>', $last)->orderBy('id')->get();

    expect($hash)->toBe(hash('sha256', $token))
        ->and(mb_strlen($token))->toBe(64)
        ->and($audits->map(fn (Audit $audit): array => [$audit->event, $audit->auditable_type, $audit->auditable_id, $audit->user_id, $audit->channel])->all())->toBe([
            ['link_created', 'user', $this->kim->id, $this->sam->id, AuditChannel::Web->value],
            // Nobody was signed in, and it was no command on the server either.
            ['link_used', 'user', $this->kim->id, null, AuditChannel::Web->value],
        ])
        ->and(MemberNotice::query()->get()->map(fn (MemberNotice $notice): array => [$notice->user_id, $notice->by_user_id, $notice->kind])->all())->toBe([
            [$this->kim->id, $this->sam->id, MemberEvent::LinkCreated],
        ]);

    $written = $audits->toJson().MemberNotice::query()->get()->toJson();

    foreach ([$token, $hash, 'join', CHOSEN, $this->kim->fresh()->password, $this->kim->fresh()->remember_token] as $secret) {
        expect($written)->not->toContain($secret);
    }

    expect($sam->isSignedIn())->toBeTrue();
});

it('writes neither the token nor the password to the log when something fails', function (): void {
    // As a server may be set up: the arguments of each call in the trace, in full.
    $settings = ['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '100'];
    $before = array_map(ini_get(...), array_combine(array_keys($settings), array_keys($settings)));
    array_walk($settings, fn (string $value, string $name): string|false => ini_set($name, $value));
    $log = new TestHandler;
    Log::swap(new Logger('test', [$log]));
    $token = linkForKim($this);
    interrupt('/^delete from "member_links"/', fn (): never => throw new RuntimeException('Disk full'));

    choosePassword(new Browser($this), $token)->assertInternalServerError();

    // Up to the call of the test itself, which has the address in its arguments.
    $written = implode("\n", array_map(fn (LogRecord $record): string => $record->message.Str::before((string) ($record->context['exception'] ?? ''), 'TestCase->call('), $log->getRecords()));
    array_walk($before, fn (string $value, string $name): string|false => ini_set($name, $value));

    expect($written)->toContain('Disk full')->toContain('redeem(')
        ->not->toContain($token)
        ->not->toContain(CHOSEN)
        ->and(Hash::check('password', $this->kim->fresh()->password))->toBeTrue();
});

it('replaces an earlier link', function (): void {
    $first = linkForKim($this);
    $second = $this->links->create($this->alex, $this->kim);
    $link = MemberLink::query()->sole();

    expect($link->user_id)->toBe($this->kim->id)
        ->and($link->created_by)->toBe($this->alex->id)
        ->and($link->expires_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($this->links->find($first))->toBeNull()
        ->and($this->links->redeem($first, CHOSEN))->toBeFalse()
        ->and($this->links->redeem($second, CHOSEN))->toBeTrue();
});

it('redeems once when posted twice', function (): void {
    $token = linkForKim($this);
    // The second request has found the link and then has to wait for the first one.
    interrupt('/^select \* from "households".* for key share$/', function () use ($token): void {
        expect($this->links->redeem($token, CHOSEN))->toBeTrue();
    });

    choosePassword(new Browser($this), $token, 'another-Secret-2')->assertGone();

    expect(Hash::check(CHOSEN, $this->kim->fresh()->password))->toBeTrue()
        ->and(Audit::query()->where('event', 'link_used')->count())->toBe(1);
});

it('leaves nothing usable when the member is deactivated or the link replaced while it is used', function (Closure $meanwhile): void {
    $token = linkForKim($this);
    interrupt('/^select \* from "households".* for key share$/', fn () => $meanwhile($this));

    choosePassword(new Browser($this), $token)->assertGone();

    expect(Hash::check('password', $this->kim->fresh()->password))->toBeTrue()
        ->and(Audit::query()->where('event', 'link_used')->exists())->toBeFalse();
})->with([
    'deactivated' => [deactivateLinked(...)],
    'replaced' => [linkForKim(...)],
]);

it('keeps a member out who is deactivated right after using the link', function (): void {
    choosePassword(new Browser($this), linkForKim($this));
    $this->travel(1)->minutes();
    $browser = logIn($this);
    deactivateLinked($this);
    $this->travel(1)->minutes();

    expect($browser->isSignedIn())->toBeFalse()
        ->and(logIn($this)->isSignedIn())->toBeFalse();
});

it('ends the link at deactivation, and at reactivation one made meanwhile', function (): void {
    linkForKim($this);
    deactivateLinked($this);

    expect(MemberLink::query()->count())->toBe(0);

    // A creation that was under way at the deactivation.
    MemberLink::factory()->for($this->kim)->create();
    resolve(MemberManager::class)->reactivate($this->sam, $this->kim);

    expect(MemberLink::query()->count())->toBe(0);
});

it('ends the link when the person changes their password themselves', function (): void {
    $token = linkForKim($this);
    $this->kim->fresh()->update(['name' => 'Kim K', 'email' => 'kim.k@example.com']);

    expect($this->links->find($token))->not->toBeNull();

    $this->actingAs($this->kim->fresh())->put('/settings/password', ['current_password' => 'password', 'password' => 'their-own-Secret-3', 'password_confirmation' => 'their-own-Secret-3'])->assertSessionHasNoErrors();

    expect($this->links->redeem($token, CHOSEN))->toBeFalse()
        ->and(Hash::check('their-own-Secret-3', $this->kim->fresh()->password))->toBeTrue();
});

/**
 * Kim's password, `password`, as it was stored when passwords were hashed at another cost.
 */
function hashAtAnotherCost(mixed $test): void
{
    // Past the model, which refuses a hash of another cost.
    DB::table('users')->where('id', $test->kim->id)->update(['password' => password_hash('password', PASSWORD_BCRYPT, ['cost' => 5])]);
    expect(Hash::needsRehash($test->kim->refresh()->password))->toBeTrue();
}

it('keeps an unused link when the person logs in, also with a password hashed at another cost', function (): void {
    hashAtAnotherCost($this);
    $token = linkForKim($this);

    expect(logIn($this, 'password')->isSignedIn())->toBeTrue()
        ->and($this->links->find($token))->not->toBeNull();
});

it('keeps the chosen password when a login with the old one, hashed at another cost, is under way', function (): void {
    hashAtAnotherCost($this);
    $token = linkForKim($this);
    $redeemed = false;
    // The login has read the person, with the old hash.
    interrupt('/^select \* from "users" .*"email" = /', function () use ($token, &$redeemed): void {
        $redeemed = $this->links->redeem($token, CHOSEN);
    });
    $browser = logIn($this, 'password', remember: true);
    $this->travel(1)->minutes();

    expect($redeemed)->toBeTrue()
        ->and(Hash::check(CHOSEN, $this->kim->fresh()->password))->toBeTrue()
        ->and($browser->isSignedIn())->toBeFalse();
});

/**
 * Uses the link while another change of the password is between its checks of the request and its save. The rules of the
 * new password run there, in production with a question to a service on the internet.
 */
function redeemWhilePasswordIsValidated(mixed $test, string $token): void
{
    $begun = false;
    PasswordRule::defaults(function () use ($test, $token, &$begun): PasswordRule {
        return PasswordRule::min(8)->rules([function () use ($test, $token, &$begun): void {
            if (! $begun) {
                $begun = true;
                expect($test->links->redeem($token, CHOSEN))->toBeTrue();
            }
        }]);
    });
}

it('is not undone by a change on the security page that was under way', function (): void {
    redeemWhilePasswordIsValidated($this, linkForKim($this));

    $this->actingAs($this->kim->fresh())->from('/settings/security')
        ->put('/settings/password', ['current_password' => 'password', 'password' => 'late-Secret-4', 'password_confirmation' => 'late-Secret-4'])
        ->assertRedirect('/settings/security')
        ->assertSessionHasErrors(['current_password' => __('validation.current_password')]);

    expect(Hash::check(CHOSEN, $this->kim->fresh()->password))->toBeTrue();
});

it('is not undone by a password reset that was under way', function (): void {
    $token = linkForKim($this);
    $reset = Password::broker()->createToken($this->kim);
    redeemWhilePasswordIsValidated($this, $token);

    $this->from('/reset-password/'.$reset)
        ->post('/reset-password', ['token' => $reset, 'email' => 'kim@example.com', 'password' => 'late-Secret-4', 'password_confirmation' => 'late-Secret-4'])
        ->assertRedirect('/reset-password/'.$reset)
        ->assertSessionHasErrors(['email' => __('passwords.token')]);

    expect(Hash::check(CHOSEN, $this->kim->fresh()->password))->toBeTrue();
});

it('ends in the same transaction as the password is changed elsewhere, under the lock of the member', function (string $way): void {
    linkForKim($this);
    $reset = Password::broker()->createToken($this->kim);
    $statements = [];
    $outside = DB::transactionLevel();
    DB::listen(function (QueryExecuted $query) use (&$statements, $outside): void {
        if (preg_match('/^(update "users" set "password"|delete from "member_links"|select \* from "users".* for no key update$)/', $query->sql, $match) === 1) {
            $statements[] = [Str::before($match[1], ' where'), DB::transactionLevel() - $outside];
        }
    });

    $new = ['password' => 'their-own-Secret-3', 'password_confirmation' => 'their-own-Secret-3'];
    $way === 'security page'
        ? $this->actingAs($this->kim->fresh())->put('/settings/password', ['current_password' => 'password', ...$new])->assertSessionHasNoErrors()
        : $this->post('/reset-password', ['token' => $reset, 'email' => 'kim@example.com', ...$new])->assertSessionHasNoErrors();

    expect($statements)->toBe([['select * from "users"', 1], ['update "users" set "password"', 1], ['delete from "member_links"', 1]])
        ->and(MemberLink::query()->count())->toBe(0)
        ->and(Hash::check('their-own-Secret-3', $this->kim->fresh()->password))->toBeTrue();
})->with(['security page', 'reset link']);

it("ends when its maker is deactivated or made a contributor, and no one else's", function (Closure $end): void {
    $byAlex = $this->links->create($this->alex, $this->kim);
    $bySam = $this->links->create($this->sam, $this->robin);

    // Something else about the maker changes.
    resolve(MemberManager::class)->changeAccount($this->sam, $this->alex, 'alex.new@example.com', MemberRole::Manager);
    expect($this->links->find($byAlex))->not->toBeNull();

    $end($this);

    expect($this->links->find($byAlex))->toBeNull()
        ->and(MemberLink::query()->sole()->user_id)->toBe($this->robin->id)
        ->and($this->links->find($bySam))->not->toBeNull();
})->with([
    'deactivated' => [fn (mixed $test) => resolve(MemberManager::class)->deactivate($test->sam, $test->alex, CarbonImmutable::parse('2026-12-01'))],
    'made a contributor' => [fn (mixed $test) => resolve(MemberManager::class)->changeAccount($test->sam, $test->alex, 'alex.new@example.com', MemberRole::Contributor)],
]);

it('leaves the limit on password changes alone when links are opened', function (): void {
    $this->actingAs($this->sam);

    foreach (range(1, 8) as $ignored) {
        $this->get(route('member-links.show', 'unknown'))->assertGone();
    }

    $this->put('/settings/password', ['current_password' => 'password', 'password' => 'their-own-Secret-3', 'password_confirmation' => 'their-own-Secret-3'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();
});

it('makes a link for another manager and the payer, but not for yourself or a deactivated member', function (): void {
    expect($this->links->create($this->sam, $this->alex))->toBeString()
        ->and($this->links->create($this->alex, $this->sam))->toBeString();

    $this->kim->forceFill(['deactivated_at' => now()])->save();
    $count = Audit::query()->count();

    expect(fn (): string => $this->links->create($this->sam, $this->sam))->toThrow(MemberChangeRefused::class, MemberChangeRefused::yourself()->getMessage())
        ->and(fn (): string => $this->links->create($this->sam, $this->kim))->toThrow(MemberChangeRefused::class, MemberChangeRefused::deactivated()->getMessage())
        ->and(MemberLink::query()->pluck('user_id')->all())->toEqualCanonicalizing([$this->alex->id, $this->sam->id])
        ->and(Audit::query()->count())->toBe($count);
});

it('makes a link only for an active manager of the same household', function (): void {
    $stranger = User::factory()->inHousehold(Household::factory()->create())->create();
    $stale = $this->alex->fresh();
    $this->alex->forceFill(['deactivated_at' => now()])->save();

    expect(fn (): string => $this->links->create($this->kim, $this->sam))->toThrow(AuthorizationException::class)
        ->and(fn (): string => $this->links->create($stale, $this->kim))->toThrow(AuthorizationException::class)
        ->and(fn (): string => $this->links->create($this->sam, $stranger))->toThrow(ModelNotFoundException::class)
        ->and(fn (): string => $this->links->create(User::factory()->create(), $this->kim))->toThrow(ModelNotFoundException::class)
        ->and(MemberLink::query()->count())->toBe(0);
});

it('locks the household, then the member, then the link', function (): void {
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/^(?:select \* from|insert into|update|delete from) "(\w+)".*?(for update|for no key update|for key share)?$/', $query->sql, $match) === 1 && (isset($match[2]) || ! str_starts_with($query->sql, 'select'))) {
            $locks[] = $match[1].(isset($match[2]) ? ' '.$match[2] : '');
        }
    });

    $token = $this->links->create($this->sam, $this->kim);

    expect(array_slice($locks, 0, 3))->toBe(['households for update', 'users for no key update', 'member_links']);

    $locks = [];
    $this->links->redeem($token, CHOSEN);

    expect(array_slice($locks, 0, 3))->toBe(['households for key share', 'users for no key update', 'member_links for update']);
});

it('keeps someone else who opens the link signed in to their own account', function (string $who): void {
    $visitor = $this->{$who};
    $visitor->forceFill(['locale' => 'en'])->save();
    $browser = logIn($this, 'password', email: $visitor->email);
    $token = linkForKim($this);
    $before = $visitor->fresh();

    $browser->get(route('member-links.show', $token))->assertOk();
    choosePassword($browser, $token)->assertRedirect(route('home'));

    expect($browser->isSignedIn())->toBeTrue()
        ->and($visitor->fresh()->getAttributes())->toBe($before->getAttributes())
        ->and(Hash::check(CHOSEN, $this->kim->fresh()->password))->toBeTrue()
        // It is on record that it was their browser.
        ->and(Audit::query()->where('event', 'link_used')->sole()->user_id)->toBe($visitor->id);
})->with(['another manager' => 'sam', 'a contributor' => 'robin']);

it('signs out the person who uses their own link while signed in', function (): void {
    $browser = logIn($this, 'password', remember: true);
    $token = linkForKim($this);

    choosePassword($browser, $token)->assertRedirect(route('login'));
    $browser->get('/login')->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('status', __('Your password is saved. You can log in with it now.')));

    expect($browser->isSignedIn())->toBeFalse();
});

it('explains a password that is not accepted and keeps the link', function (): void {
    PasswordRule::defaults(fn (): PasswordRule => PasswordRule::min(12));
    $token = linkForKim($this);
    $url = route('member-links.show', $token);

    foreach ([['short', 'short'], ['long-enough-1', 'something-else'], ['', '']] as [$password, $confirmation]) {
        $browser = new Browser($this);
        choosePassword($browser, $token, $password, $confirmation)->assertRedirect($url);

        foreach (File::files($this->sessions) as $session) {
            expect($session->getContents())->not->toContain('short')->not->toContain('long-enough-1')->not->toContain('something-else');
        }

        $browser->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->has('errors.password'));
        $this->travel(1)->minutes();
    }

    expect(fn (): bool => $this->links->redeem($token, 'short'))->toThrow(ValidationException::class)
        ->and(Hash::check('password', $this->kim->fresh()->password))->toBeTrue()
        ->and($this->links->redeem($token, 'long-enough-1'))->toBeTrue();
});

it('sends no referrer from any answer, and allows ten requests a minute', function (): void {
    $token = linkForKim($this);
    $url = route('member-links.show', $token);
    $responses = [$this->get($url)->assertOk(), $this->post($url, ['password' => '', 'password_confirmation' => ''])->assertRedirect($url), $this->get(route('member-links.show', 'unknown'))->assertStatus(410)];

    foreach (range(4, 10) as $ignored) {
        $this->get($url)->assertOk();
    }

    foreach ([...$responses, $this->get($url)->assertTooManyRequests()] as $response) {
        $response->assertHeader('Referrer-Policy', 'no-referrer');
    }

    expect($this->get('/login')->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin');
});
