<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Models\User;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;

/*
 * The costs and utilities pages on a phone: nothing may push the page wider than the window (the readings table
 * scrolls inside its own box), and a version and a reading are saved through the API from the browser session.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    // The browser reaches the app on a random local port; Sanctum treats a request as first party by host and port.
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->member = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $partner = User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->member->id]);

    $group = CostGroup::factory()->for($this->household)->create([
        'name' => 'Boende och allt som hör till bostadsrättsföreningen med ett mycket långt gruppnamn',
        'default_split_rule' => SplitRule::IncomeShare,
    ]);
    $this->fee = CostItem::factory()->for($this->household)->for($group, 'group')->create([
        'name' => 'Avgift till bostadsrättsföreningen med ett mycket långt namn som måste radbrytas',
    ]);

    // Fourteen versions, a rise every month from 2025-01.
    foreach (range(0, 13) as $step) {
        CostItemVersion::factory()->for($this->fee, 'item')->create([
            'amount_minor' => 700000 + $step * 12345,
            'split_rule' => $step % 2 === 0 ? SplitRule::IncomeShare : SplitRule::Equal,
            'valid_from' => CarbonImmutable::parse('2025-01-01')->addMonths($step)->toDateString(),
        ]);
    }

    $this->electricity = CostItem::factory()->for($this->household)->for($group, 'group')->electricity()->create([
        'name' => 'Elförbrukning och elnät för lägenheten med ett mycket långt namn som också måste radbrytas',
    ]);
    CostItemVersion::factory()->for($this->electricity, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-01-01']);

    foreach (range(0, 11) as $step) {
        UtilityReading::factory()->for($this->electricity, 'item')->create([
            'month' => CarbonImmutable::parse('2026-01-01')->addMonths($step)->toDateString(),
        ]);
    }

    $this->water = CostItem::factory()->for($this->household)->for($group, 'group')->metered('m³')->create(['name' => 'Vatten']);
    CostItemVersion::factory()->for($this->water, 'item')->create(['split_rule' => SplitRule::Equal, 'valid_from' => '2026-01-01']);

    // October is closed, so its readings are read-only.
    CostMonth::factory()->for($this->household)->closed()->create(['month' => '2026-10-01', 'payer_id' => $this->member->id]);

    $this->actingAs($this->member);
});

it('fits the costs and utilities pages inside a phone screen', function (string $url): void {
    $page = visit($url)->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // Every version timeline open: the longest content of the page.
    $page->script("document.querySelectorAll('[data-testid=\"toggle-versions\"]').forEach((button) => button.click())");

    $page->assertScript('window.innerWidth', 375)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
})->with([
    'costs' => '/costs',
    'utilities' => '/utilities',
]);

it('keeps the readings table inside its own scroll box and the dialogs inside the screen', function (): void {
    $page = visit('/utilities')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript("(() => { const box = document.querySelector('[data-testid=\"readings-{$this->electricity->id}\"]'); return box.scrollWidth > box.clientWidth && getComputedStyle(box).overflowX === 'auto'; })()");

    $costs = visit('/costs')->on()->mobile()->assertNoSmoke();
    $costs->script(pageRenderedScript());

    foreach (['add-item', 'add-group'] as $button) {
        $costs->click("[data-testid=\"{$button}\"]");
        $costs->script(waitUntilScript("document.querySelector('[role=\"dialog\"]')"));

        $costs->assertScript("(() => { const box = document.querySelector('[role=\"dialog\"]').getBoundingClientRect(); return box.left >= 0 && box.right <= window.innerWidth; })()")
            ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

        $costs->script("document.querySelector('[role=\"dialog\"] button[data-slot=\"dialog-close\"]')?.click() ?? document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))");
        $costs->script(waitUntilScript("!document.querySelector('[role=\"dialog\"]')"));
    }
});

it('adds a version in the browser and keeps the old ones', function (): void {
    $page = visit('/costs')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->click('[data-item^="Avgift"] [data-testid="add-version"]');
    $page->script(waitUntilScript("document.querySelector('#version-amount')"));

    // A blank amount is refused in the form, before any request.
    $page->type('#version-amount', 'abc')->click('[data-testid="save-version"]');
    $page->script(waitUntilScript("document.body.innerText.includes('Enter an amount like')"));

    // The month the dialog starts in is the next one; a rise of the fee from then on.
    $page->type('#version-amount', '9 100,50')->click('[data-testid="save-version"]');
    $page->script(waitUntilScript("!document.querySelector('#version-amount')"));
    $page->script("document.querySelector('[data-item^=\"Avgift\"] [data-testid=\"toggle-versions\"]').click()");
    $page->script(waitUntilScript("document.querySelector('[data-item^=\"Avgift\"] [data-version=\"2027-01\"]')?.textContent.includes('9,100.50')"));

    $versions = $this->fee->versions()->orderBy('valid_from')->get();

    expect($versions)->toHaveCount(15)
        ->and($versions->last()->valid_from->toDateString())->toBe('2027-01-01')
        ->and($versions->last()->amount_minor)->toBe(910050)
        // The earlier versions are untouched: a change adds a version and never edits one.
        ->and($versions->first()->amount_minor)->toBe(700000)
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();

    // The API's 409 for a version that a stored month rests on stays in the dialog.
    $page->script("document.querySelector('[data-item^=\"Avgift\"] [data-version=\"2025-01\"] [data-testid=\"delete-version\"]').click()");
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirm-delete\"]')"));
    $page->click('[data-testid="confirm-delete"]');
    $page->script(waitUntilScript("document.querySelector('[role=\"dialog\"] [role=\"alert\"]')?.textContent.includes('cannot be deleted')"));

    expect($this->fee->versions()->count())->toBe(15);
});

it('reads a utility that is paid the month after by its month of use', function (): void {
    $page = visit('/costs')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // Only a utility has the setting.
    $page->assertScript("document.querySelectorAll('[data-testid=\"utility-settings\"]').length", 2);

    $page->click('[data-item="Vatten"] [data-testid="utility-settings"]');
    $page->script(waitUntilScript("document.querySelector('#utility-paid-month-after')"));
    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->click('#utility-paid-month-after')
        ->click('[data-testid="save-utility-settings"]');
    $page->script(waitUntilScript("document.querySelector('[data-item=\"Vatten\"]').innerText.includes('Paid the month after it is used')"));

    expect($this->water->fresh()?->paid_month_after)->toBeTrue();

    $page = visit('/utilities')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // What is paid in December was used in November; the use of December can be entered already, and is paid in January.
    $id = $this->water->id;
    $form = "[data-testid=\"reading-form-{$id}\"]";
    $page->assertScript("document.querySelector('{$form} [data-testid=\"reading-paid-in\"]').innerText", 'Use in November, paid in December');
    $page->type("#reading-month-{$id}", '2026-12');
    $page->script(waitUntilScript("document.querySelector('{$form} [data-testid=\"reading-paid-in\"]').innerText === 'Use in December, paid in January'"));
    $page->type("#reading-{$id}-unit_price_minor", '45,50')->type("#reading-{$id}-quantity", '12,5')->click("{$form} [data-testid=\"save-reading\"]");
    $page->script(waitUntilScript("document.querySelector('[data-utility=\"Vatten\"] [data-reading=\"2027-01\"] th')?.innerText.includes('December 2026')"));

    $page->assertScript("document.querySelector('[data-utility=\"Vatten\"] [data-reading=\"2027-01\"] th').innerText.includes('Paid in January 2027')")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

    expect($this->water->readings()->sole()->month->toDateString())->toBe('2027-01-01');
});

it('saves a reading in the browser and shows a closed month as read-only', function (): void {
    $page = visit('/utilities')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // December has no reading yet: the panel says what it is planned at.
    $page->assertSee('has no reading yet, so it is planned at');

    $id = $this->water->id;
    $page->type("#reading-{$id}-unit_price_minor", '45,50')->type("#reading-{$id}-quantity", '12,5')->click("[data-testid=\"reading-form-{$id}\"] [data-testid=\"save-reading\"]");
    $page->script(waitUntilScript("document.querySelector('[data-utility=\"Vatten\"] [data-reading=\"2026-12\"] [data-testid=\"reading-total\"]')?.textContent.includes('568.75')"));

    $reading = $this->water->readings()->where('month', '2026-12-01')->sole();

    expect($reading->inputs)->toBe(['unit_price_minor' => 4550, 'quantity' => '12.5'])
        ->and($reading->total_minor)->toBe(56875);

    // A closed month shows its reading and keeps its fields and button off.
    $page->type("#reading-month-{$this->electricity->id}", '2026-10');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"reading-form-{$this->electricity->id}\"] [data-testid=\"reading-closed\"]')"));

    $page->assertScript("document.querySelector('#reading-{$this->electricity->id}-kwh').disabled")
        ->assertScript("document.querySelector('[data-testid=\"reading-form-{$this->electricity->id}\"] [data-testid=\"save-reading\"]').disabled")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
});
