<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Households\Household;
use App\Models\User;
use App\Mortgage\AmortisationRuleDefaults;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgageActual;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\MortgagePayments;
use App\Mortgage\MortgageScenario;
use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use App\Mortgage\ValuationKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    $this->household = Household::factory()->create(['name' => 'Home', 'base_currency' => 'SEK']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);
    AmortisationRuleDefaults::seed($this->household);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other', 'base_currency' => 'EUR']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
});

/**
 * The household's home and mortgage: a villa valued at 4 500 000 kr and two loan parts, a bound one of 2 470 000 kr at
 * 2.95 % and a variable one of 500 000 kr at 4 %, with a what-if next to the baseline.
 */
function mortgagePageSetup(Household $household): Mortgage
{
    $property = Property::factory()->for($household)->create(['name' => 'Villa Solsidan']);
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2024-03-01', 'amount_minor' => 450000000, 'kind' => ValuationKind::Revaluation]);
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2026-11-01', 'amount_minor' => 480000000, 'kind' => ValuationKind::Estimate]);

    $mortgage = Mortgage::factory()->for($household)->create(['name' => 'Bolånet']);
    $mortgage->ensureBaseline();

    $bound = MortgagePart::factory()->for($mortgage, 'mortgage')->fixed('2027-03-15')->create(['name' => 'Bunden', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 247000000, 'sort_order' => 1]);
    MortgagePartTerm::factory()->for($bound, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '2.9500', 'monthly_amortisation_minor' => 475000]);
    $variable = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Rörligt', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 50000000, 'sort_order' => 2]);
    MortgagePartTerm::factory()->for($variable, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '4.0000', 'monthly_amortisation_minor' => 100000]);

    MortgageScenario::factory()->for($mortgage, 'mortgage')->withAssumptions([
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2027-01-01', 'rate' => null, 'delta' => '1.0000'],
    ])->create(['name' => 'Rates up']);

    return $mortgage;
}

it('renders the mortgage with parts, scenarios and the amortisation status', function (): void {
    $mortgage = mortgagePageSetup($this->household);

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('mortgage/Index')
            ->where('today', '2026-12-17')
            ->where('currentMonth', '2026-12')
            ->where('baseCurrency', 'SEK')
            ->where('property.data.name', 'Villa Solsidan')
            ->has('valuations', 2)
            ->where('valuations.0.kind', 'estimate')
            ->where('valuations.0.counts_for_amortisation', false)
            ->where('valuations.1.kind', 'revaluation')
            ->where('valuations.1.counts_for_amortisation', true)
            ->where('valuations.1.amount', ['minor' => 450000000, 'currency' => 'SEK'])
            ->where('mortgage.data.id', $mortgage->id)
            ->where('mortgage.data.name', 'Bolånet')
            ->has('mortgage.data.parts', 2)
            ->where('mortgage.data.parts.0.name', 'Bunden')
            ->where('mortgage.data.parts.0.rate_binding_ends_on', '2027-03-15')
            ->where('mortgage.data.parts.0.current_term.rate', '2.9500')
            ->has('mortgage.data.parts.0.terms', 1)
            ->where('mortgage.data.parts.1.name', 'Rörligt')
            ->has('scenarios', 2)
            ->where('scenarios.0.name', 'Baseline')
            ->where('scenarios.0.is_baseline', true)
            ->where('scenarios.1.name', 'Rates up')
            ->where('scenarios.1.assumptions.0.type', 'rate_change')
            ->where('scenarios.1.assumptions.0.delta', '1.0000')
            // The loan to value now: 2 970 000 kr of credit at the start of the month over the revaluation, not the estimate.
            ->where('amortisation.data.valuation', ['minor' => 450000000, 'currency' => 'SEK'])
            ->where('amortisation.data.valuation_date', '2024-03-01')
            ->where('amortisation.data.exempt', false)
            ->has('amortisation.data.warnings')
            ->has('amortisation.data.crossings')
            ->has('rules', 6)
            ->where('rules.0.valid_from', '2026-04-01'));
});

it('lists the years of the baseline, never the months', function (): void {
    mortgagePageSetup($this->household);

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $page->where('projection.scenario.name', 'Baseline')
                ->where('projection.currency', 'SEK')
                ->where('projection.years.0.year', 2026)
                ->where('projection.years.0.months', 5)
                // 5 months of 4 750 + 1 000 kr.
                ->where('projection.years.0.amortisation', ['minor' => 2875000, 'currency' => 'SEK'])
                ->where('projection.years.0.balance_end', ['minor' => 297000000 - 2875000, 'currency' => 'SEK'])
                ->where('projection.years.1.year', 2027)
                ->where('projection.years.1.months', 12)
                ->where('projection.years.1.amortisation', ['minor' => 6900000, 'currency' => 'SEK'])
                ->where('projection.years.1.balance_end', ['minor' => 297000000 - 2875000 - 6900000, 'currency' => 'SEK'])
                ->where('projection.payoff_month', fn ($month): bool => preg_match('/^\d{4}-\d{2}$/', (string) $month) === 1);

            $props = $page->toArray()['props'];
            $years = $props['projection']['years'];

            // The yearly interest adds up to the total, to the minor unit, and every year says its payment.
            expect(array_sum(array_map(fn (array $year): int => $year['interest']['minor'], $years)))->toBe($props['projection']['total_interest']['minor'])
                ->and($years[0]['paid']['minor'])->toBe($years[0]['interest']['minor'] + $years[0]['amortisation']['minor'] + $years[0]['lump_sum']['minor'])
                ->and(end($years)['balance_end']['minor'])->toBe(0);
        });
});

it('reconciles every year of a baseline with a lump sum, line by line', function (): void {
    $mortgage = mortgagePageSetup($this->household);
    $mortgage->ensureBaseline()->update(['assumptions' => [
        ['type' => 'lump_sum', 'part_id' => $mortgage->parts()->orderBy('sort_order')->first()->id, 'month' => '2027-06-01', 'amount_minor' => 25000000],
    ]]);

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $years = $page->toArray()['props']['projection']['years'];
            $minor = fn (array $year, string $field): int => $year[$field]['minor'];

            // 2026: the parts open with 2 970 000 kr and nothing is paid off in a lump.
            expect($minor($years[0], 'balance_start'))->toBe(297000000)
                ->and($minor($years[0], 'lump_sum'))->toBe(0)
                // 2027: 250 000 kr is paid off in June; it is a column of its own and part of what was paid.
                ->and($minor($years[1], 'lump_sum'))->toBe(25000000)
                ->and($minor($years[1], 'amortisation'))->toBe(6900000)
                ->and($minor($years[1], 'balance_start'))->toBe($minor($years[0], 'balance_end'))
                ->and($minor($years[1], 'paid'))->toBe($minor($years[1], 'interest') + 6900000 + 25000000);

            // Every year: the balance it starts with, less the amortisation and the lump sums, is the balance it ends with,
            // and each year starts where the one before ended.
            foreach ($years as $index => $year) {
                expect($minor($year, 'balance_start') - $minor($year, 'amortisation') - $minor($year, 'lump_sum'))->toBe($minor($year, 'balance_end'))
                    ->and($minor($year, 'paid'))->toBe($minor($year, 'interest') + $minor($year, 'amortisation') + $minor($year, 'lump_sum'));

                if ($index > 0) {
                    expect($minor($year, 'balance_start'))->toBe($minor($years[$index - 1], 'balance_end'));
                }
            }
        });
});

it('says what is left to pay on each part and in all, as the credit now', function (): void {
    $mortgage = mortgagePageSetup($this->household);
    [$bound, $variable] = $mortgage->parts()->orderBy('sort_order')->get()->all();
    // The bank reported another amortisation than planned for October, and a lump sum was paid off in November.
    MortgageActual::factory()->for($bound, 'part')->create(['month' => '2026-10-01', 'interest_minor' => 600000, 'amortisation_minor' => 500000]);
    $mortgage->ensureBaseline()->update(['assumptions' => [
        ['type' => 'lump_sum', 'part_id' => $variable->id, 'month' => '2026-11-01', 'amount_minor' => 1000000],
    ]]);

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(function (Assert $page) use ($bound, $variable): void {
            // Four months are paid before December: 3 x 4 750 + 5 000 kr, and 4 x 1 000 + 10 000 kr.
            $page->where('remaining.parts', [
                ['part_id' => $bound->id, 'balance' => ['minor' => 247000000 - 1925000, 'currency' => 'SEK']],
                ['part_id' => $variable->id, 'balance' => ['minor' => 50000000 - 1400000, 'currency' => 'SEK']],
            ])->where('remaining.total', ['minor' => 297000000 - 1925000 - 1400000, 'currency' => 'SEK']);

            $props = $page->toArray()['props'];
            expect($props['remaining']['total'])->toBe($props['amortisation']['data']['current_credit']);
        });
});

it('has nothing left on a part that is paid off, and no balance for one that has not opened', function (): void {
    $mortgage = Mortgage::factory()->for($this->household)->create();
    $paid = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Paid', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 200000, 'sort_order' => 1]);
    MortgagePartTerm::factory()->for($paid, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '3.0000', 'monthly_amortisation_minor' => 100000]);
    $coming = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Coming', 'opening_month' => '2027-02-01', 'opening_balance_minor' => 5000000, 'sort_order' => 2]);
    MortgagePartTerm::factory()->for($coming, 'part')->create(['valid_from' => '2027-02-01', 'rate' => '3.0000', 'monthly_amortisation_minor' => 100000]);

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('remaining.parts', [['part_id' => $paid->id, 'balance' => ['minor' => 0, 'currency' => 'SEK']]])
            ->where('remaining.total', ['minor' => 0, 'currency' => 'SEK']));
});

it('keeps the payload bounded for a loan that never amortises', function (): void {
    $mortgage = Mortgage::factory()->for($this->household)->create();
    $mortgage->ensureBaseline();

    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => 'Interest only', 'opening_month' => '2026-08-01', 'opening_balance_minor' => 100000000]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01', 'rate' => '3.0000', 'monthly_amortisation_minor' => 0]);

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $years = $page->toArray()['props']['projection']['years'];

            // A hundred years from August 2026 is 101 calendar years; nothing monthly is sent.
            expect(count($years))->toBeLessThanOrEqual(101)
                ->and($years[0])->not->toHaveKey('rows')
                ->and($page->toArray()['props'])->not->toHaveKey('months');
            $page->where('projection.payoff_month', null);
        });
});

it('renders an empty state before a mortgage exists', function (): void {
    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('mortgage/Index')
            ->where('property', null)
            ->where('valuations', [])
            ->where('mortgage', null)
            ->where('scenarios', [])
            ->where('amortisation', null)
            ->where('projection', null)
            ->where('remaining', null)
            ->where('loanLine', null)
            ->where('costItems', [])
            ->has('rules', 6)
            ->where('baseCurrency', 'SEK'));

    // A read never writes: no property, mortgage or scenario was made by looking.
    expect(Property::query()->count())->toBe(0)
        ->and(Mortgage::query()->count())->toBe(0)
        ->and(MortgageScenario::query()->count())->toBe(0);
});

it('renders a home with its valuations before a mortgage exists', function (): void {
    $property = Property::factory()->for($this->household)->create(['name' => 'Villa Solsidan']);
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2024-03-01', 'amount_minor' => 450000000, 'kind' => ValuationKind::Purchase]);

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('mortgage/Index')
            ->where('property.data.name', 'Villa Solsidan')
            ->has('valuations', 1)
            ->where('valuations.0.kind', 'purchase')
            ->where('valuations.0.amount', ['minor' => 450000000, 'currency' => 'SEK'])
            ->where('mortgage', null)
            ->where('scenarios', [])
            ->where('amortisation', null)
            ->where('projection', null)
            ->where('remaining', null)
            ->where('loanLine', null)
            ->where('costItems', [])
            ->has('rules', 6));

    // A read never writes: the page did not make a mortgage or a baseline scenario to show the home.
    expect(Mortgage::query()->count())->toBe(0)
        ->and(MortgageScenario::query()->count())->toBe(0);
});

it('renders a mortgage that has no part, no property and no valuation yet', function (): void {
    $mortgage = Mortgage::factory()->for($this->household)->create();
    $mortgage->ensureBaseline();

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('property', null)
            ->where('valuations', [])
            ->has('mortgage.data.parts', 0)
            ->where('projection.years', [])
            ->where('projection.payoff_month', null)
            ->where('amortisation.data.warnings', ['no_valuation']));

    // A property with no valuation says the same.
    Property::factory()->for($this->household)->create();

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('property.data.name', 'Villa Solsidan')
            ->where('valuations', []));
});

it('shows only the households mortgage', function (): void {
    mortgagePageSetup($this->household);

    $foreign = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan']);
    $foreign->ensureBaseline();

    $foreignProperty = Property::factory()->for($this->otherHousehold)->create(['name' => 'Secret castle']);
    PropertyValuation::factory()->for($foreignProperty, 'property')->create(['amount_minor' => 999999999]);
    $part = MortgagePart::factory()->for($foreign, 'mortgage')->create(['name' => 'Secret part', 'opening_balance_minor' => 888888888]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01']);
    MortgageScenario::factory()->for($foreign, 'mortgage')->create(['name' => 'Secret scenario']);
    $foreignGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Secret group']);
    CostItem::factory()->for($this->otherHousehold)->for($foreignGroup, 'group')->create(['name' => 'Secret loan item', 'currency' => 'SEK']);
    AmortisationRuleDefaults::seed($this->otherHousehold);

    $body = $this->actingAs($this->sam)->get('/mortgage')->assertOk()->getContent();

    expect($body)->not->toContain('Secret')
        ->and($body)->not->toContain('999999999')
        ->and($body)->not->toContain('888888888');
});

it('shows the other household its own mortgage and none of ours', function (): void {
    mortgagePageSetup($this->household);

    $foreign = Mortgage::factory()->for($this->otherHousehold)->create(['name' => 'Secret loan']);
    $foreign->ensureBaseline();

    $part = MortgagePart::factory()->for($foreign, 'mortgage')->create(['name' => 'Secret part', 'opening_balance_minor' => 888888888]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-08-01']);
    MortgageScenario::factory()->for($foreign, 'mortgage')->create(['name' => 'Secret scenario']);
    $foreignGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Secret group']);
    CostItem::factory()->for($this->otherHousehold)->for($foreignGroup, 'group')->create(['name' => 'Secret loan item', 'currency' => 'EUR']);

    $this->actingAs($this->stranger)
        ->get('/mortgage')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('mortgage.data.name', 'Secret loan')
            ->has('mortgage.data.parts', 1)
            ->where('mortgage.data.parts.0.name', 'Secret part')
            ->has('scenarios', 2)
            ->where('scenarios.1.name', 'Secret scenario')
            ->where('property', null)
            ->where('rules', [])
            ->where('baseCurrency', 'EUR'));
});

it('offers the households own cost items for the loan line and shows the linked one', function (): void {
    $mortgage = mortgagePageSetup($this->household);
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $loan = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Lån']);
    CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Avgift']);
    CostItem::factory()->for($this->household)->for($group, 'group')->electricity()->create(['name' => 'El']);
    CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Netflix', 'currency' => 'EUR']);
    $otherGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Other group']);
    CostItem::factory()->for($this->otherHousehold)->for($otherGroup, 'group')->create(['name' => 'Foreign loan', 'currency' => 'SEK']);

    // Not linked yet: the choices are the household's fixed costs in its base currency, no utility, no foreign amount.
    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('costItems', fn ($items): bool => collect($items)->pluck('name')->all() === ['Avgift', 'Lån'])
            ->where('loanLine.item', null)
            ->where('loanLine.planned_this_month', [
                'minor' => MortgagePayments::plannedFor($mortgage, CarbonImmutable::parse('2026-12-01'))?->minor,
                'currency' => 'SEK',
            ]));

    DB::table('cost_items')->where('id', $loan->id)->update(['mortgage_id' => $mortgage->id]);

    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('loanLine.item.name', 'Lån')
            ->where('loanLine.item.mortgage_id', $mortgage->id)
            ->where('costItems.1.mortgage_id', $mortgage->id));
});

it('shows the linked cost planned this month only as the month plans it', function (string $currency, string $validFrom, bool $fromMortgage): void {
    $mortgage = mortgagePageSetup($this->household);
    $group = CostGroup::factory()->for($this->household)->create(['name' => 'Boende']);
    $loan = CostItem::factory()->for($this->household)->for($group, 'group')->create(['name' => 'Lån', 'currency' => $currency]);
    CostItemVersion::factory()->for($loan, 'item')->create(['amount_minor' => 1000000, 'currency' => $currency, 'valid_from' => $validFrom]);
    DB::table('cost_items')->where('id', $loan->id)->update(['mortgage_id' => $mortgage->id]);

    $expected = $fromMortgage ? ['minor' => MortgagePayments::plannedFor($mortgage, CarbonImmutable::parse('2026-12-01'))?->minor, 'currency' => 'SEK'] : null;

    // A month plans a linked cost from the mortgage only in the base currency and with a version in force: the page says the same.
    $this->actingAs($this->sam)
        ->get('/mortgage')
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('loanLine.item.name', 'Lån')
            ->where('loanLine.planned_this_month', $expected));
})->with([
    'in force, in the base currency' => ['SEK', '2026-08-01', true],
    'in another currency' => ['EUR', '2026-08-01', false],
    'not in force yet' => ['SEK', '2027-03-01', false],
]);

it('requires authentication', function (): void {
    $this->get('/mortgage')->assertRedirect('/login');
});
