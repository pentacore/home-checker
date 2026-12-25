<?php

declare(strict_types=1);

use App\Auth\SignInMark;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\Support\Browser;

/*
 * The mark by which the browser tells the pages of someone who has signed out: the same on the page and in the cookie, and
 * another for every sign-in and sign-out.
 */

/** The mark of a page, once it is the one the browser is given and has nothing of the person or the session in it. */
function markOf(TestResponse $page): string
{
    $mark = $page->assertOk()->inertiaProps('signInMark');

    expect($mark)->toMatch('/^[A-Za-z0-9]{104}$/')->not->toBe(session()->getId())->not->toBe(csrf_token())
        ->and($page->getContent())->toContain('<meta name="sign-in-mark" content="'.$mark.'">');

    return $mark;
}

it('is another one after a sign-in, a sign-out and the sign-in of someone else', function (): void {
    [$sam, $kim] = User::factory()->count(2)->create()->all();
    $marks = [markOf($this->get('/login'))];

    foreach ([$sam, $kim, $sam] as $person) {
        $this->post('/login', ['email' => $person->email, 'password' => 'password'])->assertRedirect();
        $marks[] = markOf($this->get('/settings/profile'));
        $this->post('/logout')->assertRedirect();
        $marks[] = markOf($this->get('/login'));
    }

    expect(array_unique($marks))->toHaveCount(7);
});

it('stays the same while the person is signed in', function (): void {
    $this->actingAs(User::factory()->create());
    $mark = markOf($this->get('/settings/profile'));

    expect(markOf($this->get('/settings/appearance')))->toBe($mark);
});

it('is another one when the session of the person was ended', function (): void {
    $sam = User::factory()->create();
    $this->post('/login', ['email' => $sam->email, 'password' => 'password']);
    $mark = markOf($this->get('/settings/profile'));

    $sam->forceFill(['sessions_revoked_at' => now()->addSecond()])->save();
    Auth::forgetGuards();
    $this->get('/settings/profile')->assertRedirect('/login');

    expect(markOf($this->get('/login')))->not->toBe($mark);
});

it('survives the session when the person comes back by the remember cookie, and nobody else gets it', function (): void {
    $sessions = Browser::useStoredSessions();
    $this->beforeApplicationDestroyed(fn (): bool => File::deleteDirectory($sessions));
    [$sam, $kim] = User::factory()->count(2)->create()->all();
    $signIn = function (User $person): Browser {
        $browser = new Browser($this);
        $browser->get('/login');
        $browser->post('/login', ['email' => $person->email, 'password' => 'password', 'remember' => 'on'])->assertRedirect();

        return $browser;
    };
    $mark = fn (Browser $browser, string $page = '/settings/profile'): string => $browser->get($page)->assertOk()->inertiaProps('signInMark');

    $browser = $signIn($sam);
    $of = $mark($browser);
    $browser->restart();
    expect($mark($browser))->toBe($of)
        // Another sign-in of the same person has a mark of its own.
        ->and($mark($signIn($sam)))->not->toBe($of);

    // The mark of someone else in the browser is worth nothing, nor one that was made up.
    foreach ([$of, 'made-up'] as $other) {
        $browser = $signIn($kim);
        $browser->restart();
        $browser->setCookie(SignInMark::COOKIE, $other);
        expect($mark($browser))->not->toBe($other);
    }

    // A sign-out ends it, also for the same person.
    $browser = $signIn($sam);
    $of = $mark($browser);
    $browser->post('/logout');
    expect($guest = $mark($browser, '/login'))->not->toBe($of);
    $browser->post('/login', ['email' => $sam->email, 'password' => 'password'])->assertRedirect();
    expect($mark($browser))->not->toBe($of)->not->toBe($guest);
});

it('gives the browser the mark in a cookie scripts can read, and only when it has another', function (): void {
    $page = $this->get('/login');
    $mark = markOf($page);
    $cookie = $page->getCookie(SignInMark::COOKIE, decrypt: false);

    expect($cookie?->getValue())->toBe($mark)
        ->and($cookie->isHttpOnly())->toBeFalse()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getExpiresTime())->toBe(0);

    $this->withUnencryptedCookie(SignInMark::COOKIE, $mark)->get('/login')->assertCookieMissing(SignInMark::COOKIE);
    $this->withUnencryptedCookie(SignInMark::COOKIE, 'of-someone-before')->get('/login')->assertPlainCookie(SignInMark::COOKIE, $mark);
});

it('gives the new mark with the answer to the sign-out itself', function (): void {
    $this->actingAs(User::factory()->create());
    $mark = markOf($this->get('/settings/profile'));

    $new = $this->withUnencryptedCookie(SignInMark::COOKIE, $mark)->post('/logout')->getCookie(SignInMark::COOKIE, decrypt: false);

    expect($new?->getValue())->toBeString()->not->toBe($mark);
});
