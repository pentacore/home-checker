<?php

declare(strict_types=1);

use App\Costs\CostMonth;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;

/*
 * The household and profile pages change things through the API, with the browser session as the credential (cookie, XSRF
 * header and a same-origin Referer). Feature tests cannot see that wiring, so it runs once here, on a phone.
 */

it('changes the language on the profile page, also as a contributor', function (bool $manager): void {
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $household = Household::factory()->create();
    $person = $manager
        ? User::factory()->inHousehold($household)->create(['locale' => 'sv'])
        : User::factory()->inHousehold($household)->contributor()->create(['locale' => 'sv']);
    $this->actingAs($person);

    $page = visit('/settings/profile')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // The language applies to the next props, so the heading changes without a page load by hand.
    $page->click('#locale');
    $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length > 0"));
    $page->click('[role="option"]:has-text("Engelska")');
    $page->script(waitUntilScript("document.querySelector('h1')?.innerText === 'Profile settings'"));
    $page->script(waitUntilScript("document.querySelector('#locale').innerText.trim() === 'English'"));

    expect($person->fresh()->locale)->toBe('en')
        ->and($page->script('document.documentElement.lang'))->toBe('en')
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
})->with(['a manager' => true, 'a contributor' => false]);

it('adds an income through the api from a phone', function (): void {
    // The browser reaches the app on a random local port; Sanctum treats a request as first party by host and port.
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $household = Household::factory()->create();
    $sam = User::factory()->inHousehold($household)->create(['name' => 'Sam', 'locale' => 'en']);
    User::factory()->inHousehold($household)->create(['name' => 'Alex']);
    $household->update(['payer_id' => $sam->id]);
    $this->actingAs($sam);

    $page = visit('/settings/household')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // Each person's language is on their own profile page.
    $page->assertScript("document.querySelector('#locale') === null");

    // The settings say plainly where an invoice goes.
    $page->assertSee('is sent to the AI provider this installation is configured with');

    // A typed amount in major units reaches the API as minor units, and the list shows the new entry.
    $page->type('#income-amount', '36 400,50')->click('button:has-text("Add income")');
    $page->script(waitUntilScript("document.body.innerText.includes('36,400.50')"));

    expect($sam->incomes()->sole()->amount_minor)->toBe(3640050);

    // An amount with two decimal marks is refused in the form, before any request.
    $page->type('#income-amount', '1,234.50')->click('button:has-text("Add income")');
    $page->script(waitUntilScript("document.body.innerText.includes('Enter an amount like')"));

    // The API's own 422 for a date that already has an income is shown next to the field.
    $page->type('#income-amount', '100')->click('button:has-text("Add income")');
    $page->script(waitUntilScript("document.body.innerText.includes('has already been taken')"));

    expect($sam->incomes()->count())->toBe(1)
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
});

it('says why the payer cannot be changed, and saves it once that is mended', function (): void {
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $household = Household::factory()->create();
    $sam = User::factory()->inHousehold($household)->create(['name' => 'Sam', 'locale' => 'en']);
    $alex = User::factory()->inHousehold($household)->create(['name' => 'Alex']);
    $household->update(['payer_id' => $sam->id]);
    MemberIncome::factory()->for($sam)->create(['amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    $this->actingAs($sam);

    $page = visit('/settings/household')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // Alex has no income, which is no field of this form.
    $page->click('#payer');
    $page->click('[role="option"]:has-text("Alex")');
    $page->click('button:has-text("Save")');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"api-action-alert\"]')?.innerText.includes('Alex')"));

    expect($household->fresh()->payer_id)->toBe($sam->id)
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();

    MemberIncome::factory()->for($alex)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    $page->click('button:has-text("Save")');
    // The page is read again when the change went through.
    $page->script(waitUntilScript("performance.getEntriesByType('resource').some((entry) => new URL(entry.name).pathname === '/settings/household')"));
    $page->assertScript("document.querySelector('[data-testid=\"api-action-alert\"]') === null");

    expect($household->fresh()->payer_id)->toBe($alex->id);
});

it('deletes a mistaken income after asking, and shows the refusal for one a stored month rests on', function (): void {
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $household = Household::factory()->create();
    $sam = User::factory()->inHousehold($household)->create(['name' => 'Sam', 'locale' => 'en']);
    User::factory()->inHousehold($household)->create(['name' => 'Alex']);
    $household->update(['payer_id' => $sam->id]);
    CostMonth::factory()->for($household)->create(['month' => '2026-11-01']);
    $kept = MemberIncome::factory()->create(['user_id' => $sam->id, 'amount' => Money::of(3640000, 'SEK'), 'valid_from' => '2026-08-01']);
    $typo = MemberIncome::factory()->create(['user_id' => $sam->id, 'amount' => Money::of(41000000, 'SEK'), 'valid_from' => '2027-01-01']);
    $this->actingAs($sam);

    $page = visit('/settings/household')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // Asked first: cancelling deletes nothing.
    $page->click('[data-testid="delete-income-'.$typo->id.'"]');
    $page->script(waitUntilScript("document.querySelector('[role=\"dialog\"]')?.innerText.includes('Delete this income?')"));
    $page->assertScript("document.querySelector('[role=\"dialog\"]').innerText.includes('410,000.00')");
    $page->click('[role="dialog"] button:has-text("Cancel")');
    $page->script(waitUntilScript("document.querySelector('[role=\"dialog\"]') === null"));

    expect(MemberIncome::query()->whereKey($typo->id)->exists())->toBeTrue();

    $page->click('[data-testid="delete-income-'.$typo->id.'"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirm-delete\"]') !== null"));
    $page->click('[data-testid="confirm-delete"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"income-{$typo->id}\"]') === null"));

    expect(MemberIncome::query()->whereKey($typo->id)->exists())->toBeFalse();

    // The income November rests on cannot go: the API's refusal stays in the dialog, and the income stays listed.
    $page->click('[data-testid="delete-income-'.$kept->id.'"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirm-delete\"]') !== null"));
    $page->click('[data-testid="confirm-delete"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"api-action-alert\"]')?.innerText.includes('An income that a stored month rests on cannot be deleted.')"));

    expect(MemberIncome::query()->whereKey($kept->id)->exists())->toBeTrue()
        ->and($page->script("document.querySelector('[data-testid=\"income-{$kept->id}\"]') !== null"))->toBeTrue()
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
});
