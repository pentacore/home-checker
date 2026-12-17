<?php

declare(strict_types=1);

use App\Households\Household;
use App\Models\User;
use App\Mortgage\AmortisationRuleDefaults;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\MortgageScenario;
use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use App\Mortgage\ValuationKind;

/*
 * The mortgage page on a phone: nothing may push the page wider than the window (the tables scroll inside their own
 * boxes), a dialog stays inside the screen, and a part is added and scenarios compared through the API from the
 * browser session.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    // The browser reaches the app on a random local port; Sanctum treats a request as first party by host and port.
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->member = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $this->household->update(['payer_id' => $this->member->id]);
    AmortisationRuleDefaults::seed($this->household);

    $property = Property::factory()->for($this->household)->create(['name' => 'Villa Solsidan med ett mycket långt namn som måste radbrytas på en telefon']);
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2024-03-01', 'amount_minor' => 450000000, 'kind' => ValuationKind::Revaluation]);

    $this->mortgage = Mortgage::factory()->for($this->household)->create(['name' => 'Bolånet']);
    $this->mortgage->ensureBaseline();

    // A bound part whose binding ends within six months, and a variable one.
    $bound = MortgagePart::factory()->for($this->mortgage, 'mortgage')->fixed('2027-03-15')->create(['name' => 'Bunden del med ett mycket långt namn som också måste radbrytas', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 230000000, 'sort_order' => 1]);
    MortgagePartTerm::factory()->for($bound, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '3.0500', 'monthly_amortisation_minor' => 400000]);
    $variable = MortgagePart::factory()->for($this->mortgage, 'mortgage')->create(['name' => 'Rörligt', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 50000000, 'sort_order' => 2]);
    MortgagePartTerm::factory()->for($variable, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '4.0000', 'monthly_amortisation_minor' => 100000]);

    MortgageScenario::factory()->for($this->mortgage, 'mortgage')->withAssumptions([
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2027-01-01', 'rate' => null, 'delta' => '1.0000'],
    ])->create(['name' => 'Rates up']);

    $this->actingAs($this->member);
});

it('fits the mortgage page inside a phone screen', function (): void {
    $page = visit('/mortgage')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // The months table open and a comparison made: the widest content of the page.
    $page->click('[data-testid="show-months"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"months-table\"] tbody tr')"));
    $page->click('[data-testid="compare"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"compare-table\"] tbody tr')"));

    $page->assertScript('window.innerWidth', 375)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        // The tables scroll inside their own boxes.
        ->assertScript("(() => { const box = document.querySelector('[data-testid=\"years-table\"]'); return box.scrollWidth > box.clientWidth && ['auto', 'scroll'].includes(getComputedStyle(box).overflowX); })()")
        ->assertScript("(() => { const box = document.querySelector('[data-testid=\"compare-table\"]'); return box.scrollWidth > box.clientWidth && getComputedStyle(box).overflowX === 'auto'; })()")
        // The binding of the bound part ends within six months of today.
        ->assertScript("document.querySelector('[data-part^=\"Bunden\"] [data-testid=\"binding-warning\"]') !== null");

    foreach (['add-part', 'new-scenario'] as $button) {
        $page->click("[data-testid=\"{$button}\"]");
        $page->script(waitUntilScript("document.querySelector('[role=\"dialog\"]')"));

        $page->assertScript("(() => { const box = document.querySelector('[role=\"dialog\"]').getBoundingClientRect(); return box.left >= 0 && box.right <= window.innerWidth; })()")
            ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

        $page->script("document.querySelector('[role=\"dialog\"] button[data-slot=\"dialog-close\"]').click()");
        $page->script(waitUntilScript("!document.querySelector('[role=\"dialog\"]')"));
    }
});

it('adds a part and compares scenarios in the browser', function (): void {
    $page = visit('/mortgage')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->click('[data-testid="add-part"]');
    $page->script(waitUntilScript("document.querySelector('#part-name')"));

    // A rate that is not a percent is refused in the form, before any request.
    $page->type('#part-name', 'Tillägg')->type('#part-balance', '300 000')->type('#part-rate', '101')->type('#part-amortisation', '1 500')->click('[data-testid="save-part"]');
    $page->script(waitUntilScript("document.body.innerText.includes('Enter a rate like')"));

    expect(MortgagePart::query()->where('name', 'Tillägg')->exists())->toBeFalse();

    $page->script("(() => { const input = document.querySelector('#part-rate'); input.value = ''; input.dispatchEvent(new Event('input', { bubbles: true })); })()");
    $page->type('#part-rate', '3,5')->click('[data-testid="save-part"]');
    $page->script(waitUntilScript("!document.querySelector('#part-name')"));
    $page->script(waitUntilScript("document.querySelector('[data-part=\"Tillägg\"]')"));

    $part = MortgagePart::query()->where('name', 'Tillägg')->sole();
    $term = $part->terms()->sole();

    expect($part->opening_balance_minor)->toBe(30000000)
        ->and($term->rate)->toBe('3.5000')
        ->and($term->monthly_amortisation_minor)->toBe(150000);

    // The baseline and the what-if are the two first scenarios chosen; the API answers with when each is paid off.
    $page->click('[data-testid="compare"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"compare-table\"] tbody tr[data-compared=\"Rates up\"]')"));

    $page->assertScript("document.querySelector('[data-compared=\"Rates up\"] [data-testid=\"interest-difference\"]').textContent.trim().startsWith('+')")
        ->assertScript("document.querySelectorAll('[data-testid=\"compare-table\"] tbody tr').length === 2")
        ->assertScript("document.querySelector('[data-testid=\"line-chart\"]') !== null");
});
