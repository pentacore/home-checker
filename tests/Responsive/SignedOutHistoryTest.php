<?php

declare(strict_types=1);

use App\Models\User;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalShares;
use App\Personal\ShareLevel;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\PersonalHome;

/*
 * What the browser keeps of the pages of someone who has signed out: Back never draws it, and asks the server instead. The
 * test server is plain http, as a server at home is.
 */

/** On the page of Sam's month, and on no page of a guest or of Kim. */
const SAMS_SECRET = 'Klätterkortet';

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    Http::fake(['api.frankfurter.dev/*' => Http::response('', 404)]);

    $home = PersonalHome::make();
    $this->sam = $home->sam;
    $this->kim = $home->kim;
    $home->rent->update(['name' => SAMS_SECRET]);
    PersonalHome::payment($this->sam, SAMS_SECRET, 30000);
    resolve(PersonalMonthEditor::class)->open($this->sam, PersonalHome::month('2026-12'));
});

function historyWait(mixed $page, string $condition): void
{
    $page->script(waitUntilScript($condition));
}

/** Signs in by the form, from any page that leads to it. */
function historySignIn(mixed $page, User $user): void
{
    historyWait($page, "document.querySelector('#email')");
    $page->type('#email', $user->email)->type('#password', 'password')->click('[data-test="login-button"]');
    historyWait($page, "document.querySelector('[data-test=\"sidebar-menu-button\"]')");
}

/** A browser in which Sam is signed in and has gone from the home page to another one. */
function historyOfSam(mixed $login, User $sam, string $path = '/personal/months'): mixed
{
    $page = $login->resize(1280, 812);
    historySignIn($page, $sam);
    $page->click('[data-sidebar="content"] a[href="'.$path.'"]');
    historyWait($page, "window.location.pathname === '{$path}' && document.body.innerText.includes('".SAMS_SECRET."')");

    return $page;
}

function historySignOut(mixed $page): void
{
    $page->click('[data-test="sidebar-menu-button"]');
    $page->click('[data-test="logout-button"]');
    historyWait($page, "window.location.pathname === '/login' && document.querySelector('#email')");
}

/**
 * Marks the document that is open now, and notes for the tab if the secret is ever drawn in it, seen or not. `$tab` is the
 * window it is about.
 */
function historyWatch(mixed $page, string $tab = 'window'): void
{
    $secret = SAMS_SECRET;
    $page->script(<<<JS
        (() => {
            const tab = {$tab};
            tab.sessionStorage.removeItem('drawn');
            tab.isSameDocument = true;
            new tab.MutationObserver(() => {
                if (tab.document.body.textContent.includes('{$secret}')) {
                    tab.sessionStorage.setItem('drawn', 'yes');
                }
            }).observe(tab.document.body, { subtree: true, childList: true, characterData: true });
        })()
        JS);
}

/** Once the server has been asked for another document, that it shows what it should and never drew the secret. */
function historyAsked(mixed $page, string $shown, string $tab = 'window'): void
{
    historyWait($page, "!{$tab}.isSameDocument && {$tab}.document.querySelector('{$shown}')");

    expect($page->script("{$tab}.sessionStorage.getItem('drawn')"))->toBeNull()
        ->and($page->script("{$tab}.document.body.innerText.includes('".SAMS_SECRET."')"))->toBeFalse()
        ->and($page->script("{$tab}.document.body.style.opacity"))->toBe('');
}

it('asks the server on Back after a sign-out', function (string $path): void {
    $page = historyOfSam(visit('/login'), $this->sam, $path);
    historySignOut($page);
    historyWatch($page);
    $page->script('window.history.back()');

    historyAsked($page, '#email');
    $page->assertPathIs('/login');
})->with(['Min månad' => '/personal/months', 'a page of the household' => '/costs']);

it('gives the next person their own page on Back', function (): void {
    $page = historyOfSam(visit('/login'), $this->sam);
    historySignOut($page);
    historySignIn($page, $this->kim);
    historyWatch($page);
    // Past the login page.
    $page->script('window.history.go(-2)');

    historyAsked($page, '[data-testid="start"]');
    $page->assertPathIs('/personal/months');
});

it('asks the server on Back when the session ended and someone else signed in', function (): void {
    $page = historyOfSam(visit('/login'), $this->sam);
    $this->sam->forceFill(['sessions_revoked_at' => now()])->save();
    // The server of the tests is this process, which would remember who Sam was.
    Auth::forgetGuards();
    $page->click('[data-sidebar="content"] a[href="/personal/payments"]');
    historyWait($page, "window.location.pathname === '/login'");
    historySignIn($page, $this->kim);
    historyWatch($page);
    $page->script('window.history.go(-2)');

    historyAsked($page, '[data-testid="start"]');
});

it('asks the server on Back to a document of someone who has signed out', function (): void {
    // The tab is a window of another one, which sees all that is drawn in it from one document to the next.
    $page = historyOfSam(visit('/login'), $this->sam);
    $page->script("window.tab = window.open('/personal/months'); undefined");
    historyWait($page, "window.tab.document.body?.innerText.includes('".SAMS_SECRET."')");
    historySignOut($page);
    $page->script("window.tab.isSameDocument = true; window.tab.location.href = '/forgot-password'; undefined");
    historyWait($page, "!window.tab.isSameDocument && window.tab.document.querySelector('#email')");

    $page->script(<<<'JS'
        (() => {
            window.drawn = [];
            window.tab.isSameDocument = true;
            setInterval(() => window.drawn.push(window.tab.document.querySelector('#app')?.textContent ?? ''), 0);
            window.tab.history.back();
        })()
        JS);

    historyWait($page, "!window.tab.isSameDocument && window.tab.location.pathname === '/login' && window.tab.document.querySelector('#email')");
    expect($page->script("window.drawn.some((text) => text.includes('".SAMS_SECRET."'))"))->toBeFalse();
});

it('goes back and forward for the same person without asking the server', function (): void {
    PersonalHome::payment($this->sam, 'Gym', 30000);
    $page = historyOfSam(visit('/login'), $this->sam)->resize(1280, 400);
    historyWatch($page);
    $page->script('window.scrollTo(0, 150)');
    // Inertia stores where the page was a moment after it was scrolled.
    historyWait($page, 'window.history.state.documentScrollPosition?.top === 150');
    $page->click('[data-sidebar="content"] a[href="/personal/payments"]');
    historyWait($page, "window.location.pathname === '/personal/payments' && document.body.innerText.includes('Gym')");

    $page->script('window.history.back()');
    historyWait($page, "window.location.pathname === '/personal/months' && document.querySelector('[data-testid=\"month-figures\"]') && window.scrollY === 150");
    $page->script('window.history.forward()');
    historyWait($page, "window.location.pathname === '/personal/payments' && document.body.innerText.includes('Gym')");

    expect($page->script('window.isSameDocument'))->toBeTrue();
});

it('goes back to an earlier document of the same person with what Inertia kept of it', function (): void {
    $page = historyOfSam(visit('/login'), $this->sam)->resize(1280, 400);
    // As a form that is remembered does.
    $page->script("window.history.replaceState({ ...window.history.state, page: { ...window.history.state.page, rememberedState: { probe: 'typed' } } }, '')");
    $page->script('window.scrollTo(0, 150)');
    historyWait($page, 'window.history.state.documentScrollPosition?.top === 150');
    $page->script("window.isSameDocument = true; window.location.href = '/personal/payments'; undefined");
    historyWait($page, "!window.isSameDocument && document.querySelector('h1') && window.location.pathname === '/personal/payments'");

    $page->script('window.history.back()');
    historyWait($page, "window.location.pathname === '/personal/months' && document.querySelector('[data-testid=\"month-figures\"]') && window.scrollY === 150");

    // Not loaded once more.
    expect($page->script("performance.getEntriesByType('navigation')[0].type"))->toBe('back_forward')
        ->and($page->script('window.history.state.page.rememberedState?.probe'))->toBe('typed');
});

it('clears a tab left open when the person signs out in another', function (string $event): void {
    $page = historyOfSam(visit('/login'), $this->sam);
    $page->script("window.tab = window.open('/personal/months'); undefined");
    historyWait($page, "window.tab.document.querySelector('[data-testid=\"month-figures\"]')");
    $page->script("window.tab.document.querySelector('[data-sidebar=\"content\"] a[href=\"/personal/shared\"], [data-sidebar=\"content\"] a[href=\"/ledger\"]').click()");
    historyWait($page, "window.tab.location.pathname === '/ledger'");
    historySignOut($page);
    historyWatch($page, 'window.tab');
    $page->script($event);

    historyAsked($page, '#email', 'window.tab');
})->with([
    'Back' => 'window.tab.history.back()',
    'turned to again' => "window.tab.document.dispatchEvent(new Event('visibilitychange'))",
    // The browser of the tests keeps no pages whole, so the events of one that does are sent to it.
    'shown whole from the back-forward cache' => "window.tab.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true })); window.tab.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))",
]);

it('says that nothing is saved on a page from before the same person signed in again in another window', function (int $width, string $locale): void {
    $this->sam->update(['locale' => $locale]);
    $again = $locale === 'sv' ? 'Du har loggat in på nytt. Ladda om sidan och försök igen.' : 'You have signed in again. Reload the page and try again.';
    $page = historyOfSam(visit('/login'), $this->sam)->resize($width, 812);
    $noteOf = fn (): ?string => $this->sam->personalMonths()->sole()->lines()->where('name', SAMS_SECRET)->sole()->refresh()->note;
    $type = function (string $text) use ($page): void {
        $page->click('[data-line="'.SAMS_SECRET.'"] [data-testid="edit-line"]');
        historyWait($page, "document.querySelector('#personal-note')");
        $page->type('#personal-note', $text);
    };
    $type('Half a sentence');

    // Another window side by side with this one, which is seen all the time: the browser has the mark of the new sign-in.
    $page->script("document.cookie = 'sign_in_mark=again; path=/'; window.isSameDocument = true");
    $page->click('[data-testid="save-line"]');
    historyWait($page, "document.querySelector('[role=\"dialog\"] [data-testid=\"api-action-alert\"]')");
    $page->screenshot(false, "history-signed-in-again-{$width}-{$locale}");

    expect($page->script("document.querySelector('[data-testid=\"api-action-alert\"]').innerText"))->toContain($again)
        ->and($page->script("document.querySelector('#personal-note').value"))->toBe('Half a sentence')
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue()
        ->and($noteOf())->toBeNull();

    // The button loads the page of whoever is signed in now, where it can be saved.
    $page->click('[data-testid="reload-page"]');
    historyWait($page, "!window.isSameDocument && document.querySelector('[data-testid=\"month-figures\"]')");
    $type('A whole one');
    $page->click('[data-testid="save-line"]');
    historyWait($page, "!document.querySelector('[role=\"dialog\"]')");
    expect($noteOf())->toBe('A whole one');
})->with([[375, 'sv'], [1280, 'en']]);

it('keeps what is typed when the mark was renewed for the same person', function (): void {
    $page = historyOfSam(visit('/login'), $this->sam);
    $note = function (string $text) use ($page): void {
        $page->click('[data-line="'.SAMS_SECRET.'"] [data-testid="edit-line"]');
        historyWait($page, "document.querySelector('#personal-note')");
        $page->type('#personal-note', $text);
    };
    $before = $page->script('window.history.state.page.props.signInMark');
    historyWatch($page);

    // The session has lost its mark, and the browser too. What is saved then loads the page again in its place.
    session()->forget('sign_in_mark');
    session()->save();

    $page->script("document.cookie = 'sign_in_mark=; path=/; max-age=0'");
    $note('First');
    $page->click('[data-testid="save-line"]');
    historyWait($page, "!document.querySelector('[role=\"dialog\"]') && window.history.state.page.props.signInMark !== '{$before}'");

    $note('Half a sen');
    $page->script("document.dispatchEvent(new Event('visibilitychange')); undefined");
    // A page that is asked for again is gone by then.
    $page->script('new Promise((resolve) => setTimeout(resolve, 500))');

    expect($page->script('window.isSameDocument'))->toBeTrue()
        ->and($page->script("document.querySelector('#personal-note').value"))->toBe('Half a sen');
});

/** Lets the next answer for a month take a while. The server is this process: the browser has to act by itself meanwhile. */
function historyIsSlow(): void
{
    $slow = true;
    Event::listen(RouteMatched::class, function (RouteMatched $event) use (&$slow): void {
        if ($slow && $event->route->getName() === 'personal-pages.month') {
            $slow = false;
            Sleep::usleep(1_000_000);
        }
    });
}

it('shows the page again on Forward before the server has answered', function (): void {
    $page = historyOfSam(visit('/login'), $this->sam);
    historySignOut($page);
    historyWatch($page);
    historyIsSlow();
    $page->script('window.history.back(); setTimeout(() => { window.hidden = getComputedStyle(document.body).opacity; window.history.forward(); }, 300); undefined');
    historyWait($page, "window.location.pathname === '/login' && window.hidden !== undefined && getComputedStyle(document.body).opacity === '1' && getComputedStyle(document.documentElement).opacity === '1'");

    expect($page->script('window.hidden'))->toBe('0')
        ->and($page->script("document.querySelector('#email').matches(':enabled') && !document.body.inert"))->toBeTrue()
        ->and($page->script("window.sessionStorage.getItem('drawn')"))->toBeNull();
    // It is in use again.
    $page->type('#email', 'sam@example.com');
    expect($page->script("document.querySelector('#email').value"))->toBe('sam@example.com');
});

it('offers to load the page again when the loading was stopped', function (): void {
    $page = historyOfSam(visit('/login'), $this->sam);
    historySignOut($page);
    historyWatch($page);
    historyIsSlow();
    $page->script('window.history.back(); setTimeout(() => window.stop(), 300); undefined');
    historyWait($page, "document.querySelector('[data-testid=\"load-again\"]')?.checkVisibility()");

    expect($page->script('window.isSameDocument'))->toBeTrue()
        ->and($page->script('getComputedStyle(document.body).opacity'))->toBe('0');

    $page->click('[data-testid="load-again"]');
    historyAsked($page, '#email');
    $page->assertPathIs('/login');
});

it('does not send the next person to the page of the one before', function (): void {
    PersonalHome::payment($this->kim, 'Gym', 30000);
    PersonalShares::set($this->kim, $this->sam, ShareLevel::All, true);
    $page = historyOfSam(visit('/login'), $this->sam);
    $page->click('[data-sidebar="content"] a[href="/personal/shared"]');
    historyWait($page, "window.location.pathname === '/personal/shared'");
    $page->click("main a[href=\"/personal/shared/{$this->kim->id}/payments\"]");
    historyWait($page, "document.body.innerText.includes('Gym')");
    historySignOut($page);
    historyWatch($page);
    $page->script('window.history.back()');
    historyAsked($page, '#email');

    historySignIn($page, $this->kim);
    $page->assertPathIs('/dashboard');
});

it('hides a page the browser keeps whole until it is known to be of the same person', function (): void {
    $page = historyOfSam(visit('/login'), $this->sam);
    historyWatch($page);

    $page->script("window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))");
    expect($page->script('getComputedStyle(document.body).opacity'))->toBe('0');

    $page->script("window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))");
    expect($page->script('getComputedStyle(document.body).opacity'))->toBe('1')
        ->and($page->script('window.isSameDocument'))->toBeTrue()
        ->and($page->script("document.body.innerText.includes('".SAMS_SECRET."')"))->toBeTrue();
});
