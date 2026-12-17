<?php

declare(strict_types=1);

use App\Households\Household;
use App\Models\User;

/*
 * The household page changes things only through the API, with the browser session as the credential (cookie, XSRF
 * header and a same-origin Referer). Feature tests cannot see that wiring, so it runs once here, on a phone.
 */

it('changes the language and adds an income through the api from a phone', function (): void {
    // The browser reaches the app on a random local port; Sanctum treats a request as first party by host and port.
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $household = Household::factory()->create();
    $sam = User::factory()->inHousehold($household)->create(['name' => 'Sam', 'locale' => 'sv']);
    User::factory()->inHousehold($household)->create(['name' => 'Alex']);
    $household->update(['payer_id' => $sam->id]);
    $this->actingAs($sam);

    $page = visit('/settings/household')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // The language applies to the next props, so the heading changes without a page load by hand.
    $page->click('#locale');
    $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length > 0"));
    $page->click('[role="option"]:has-text("Engelska")');
    $page->script(waitUntilScript("document.querySelector('h1')?.textContent === 'Household settings'"));

    expect($sam->fresh()->locale)->toBe('en');

    // The settings say plainly where an invoice goes, in the language that was just chosen.
    $page->assertSee('is sent to the AI provider this installation is configured with');

    // A typed amount in major units reaches the API as minor units, and the list shows the new entry.
    $page->type('#income-amount', '38 000,50')->click('button:has-text("Add income")');
    $page->script(waitUntilScript("document.body.innerText.includes('38,000.50')"));

    expect($sam->incomes()->sole()->amount_minor)->toBe(3800050);

    // An amount with two decimal marks is refused in the form, before any request.
    $page->type('#income-amount', '1,234.50')->click('button:has-text("Add income")');
    $page->script(waitUntilScript("document.body.innerText.includes('Enter an amount like')"));

    // The API's own 422 for a date that already has an income is shown next to the field.
    $page->type('#income-amount', '100')->click('button:has-text("Add income")');
    $page->script(waitUntilScript("document.body.innerText.includes('has already been taken')"));

    expect($sam->incomes()->count())->toBe(1)
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
});
