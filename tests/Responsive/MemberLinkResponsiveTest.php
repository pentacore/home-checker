<?php

declare(strict_types=1);

use App\Households\Household;
use App\Households\MemberLinks;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/*
 * A one-time link on a phone, from the choice of a password to the login. The way from its page to the next is a full
 * page load, which only a real browser shows.
 */

const SHOWN_ERROR = "[...document.querySelectorAll('p.text-red-600')].some((error) => error.offsetParent !== null)";

beforeEach(function (): void {
    config(['app.default_locale' => 'sv']);
    $household = Household::factory()->create();
    $this->sam = User::factory()->inHousehold($household)->create(['name' => 'Sam']);
    $this->kim = User::factory()->inHousehold($household)->notContributing()->create(['name' => 'Kim', 'email' => 'kim@example.com']);
    $household->update(['payer_id' => $this->sam->id]);
    $this->path = route('member-links.show', resolve(MemberLinks::class)->create($this->sam, $this->kim), absolute: false);
});

it('leads from the link to the login, where a mistake is still explained', function (): void {
    $page = visit($this->path)->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->assertSee('Välj ditt lösenord')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

    $page->type('#password', 'a-new-Secret-1')->type('#password_confirmation', 'something-else')->click('[data-test="member-link-button"]');
    $page->script(waitUntilScript(SHOWN_ERROR));
    expect(Hash::check('password', $this->kim->fresh()->password))->toBeTrue();

    $page->type('#password', 'a-new-Secret-1')->type('#password_confirmation', 'a-new-Secret-1')->click('[data-test="member-link-button"]');
    $page->script(waitUntilScript("window.location.pathname === '/login' && document.body.innerText.includes('Ditt lösenord är sparat')"));
    expect(Hash::check('a-new-Secret-1', $this->kim->fresh()->password))->toBeTrue();

    // Back on this page with an error, and not on the used link.
    $page->type('#email', 'kim@example.com')->type('#password', 'wrong')->click('[data-test="login-button"]');
    $page->script(waitUntilScript(SHOWN_ERROR));
    $page->assertPathIs('/login');
});

it('leaves a link that does not work for the login by a full load', function (): void {
    $page = visit('/join/unknown')->on()->mobile();
    $page->script(pageRenderedScript());
    $page->assertSee('Länken fungerar inte')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript('document.referrer', '');

    $page->script('window.sameDocument = true');
    $page->click('Logga in');
    $page->script(waitUntilScript("window.location.pathname === '/login' && document.querySelector('#email')"));
    $page->assertScript('window.sameDocument === undefined');
});

it('tells someone else who is signed in that the password is saved, and keeps them signed in', function (): void {
    $this->actingAs($this->sam);
    $page = visit($this->path)->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->type('#password', 'a-new-Secret-1')->type('#password_confirmation', 'a-new-Secret-1')->click('[data-test="member-link-button"]');
    $page->script(waitUntilScript("window.location.pathname === '/dashboard' && document.body.innerText.includes('Lösenordet för kim@example.com är sparat')"));

    expect(Hash::check('a-new-Secret-1', $this->kim->fresh()->password))->toBeTrue();
});
