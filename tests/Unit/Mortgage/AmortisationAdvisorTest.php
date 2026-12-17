<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Household;
use App\Money\Money;
use App\Mortgage\AmortisationAdvisor;
use App\Mortgage\AmortisationRule;
use App\Mortgage\AmortisationRuleDefaults;
use App\Mortgage\AmortisationStatus;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\MortgageProjector;
use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use App\Mortgage\ValuationKind;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->household = Household::factory()->create(['base_currency' => 'SEK']);
    $this->mortgage = Mortgage::factory()->for($this->household)->create();
    $this->property = Property::factory()->for($this->household)->create();
    AmortisationRuleDefaults::seed($this->household);
});

/**
 * A valuation of the home.
 */
function homeValue(Property $property, int $minor, string $on = '2024-03-01', ValuationKind $kind = ValuationKind::Purchase): PropertyValuation
{
    return PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => $on, 'amount_minor' => $minor, 'kind' => $kind]);
}

/**
 * A loan part with its first term at its opening month.
 */
function loanPart(Mortgage $mortgage, int $balance, string $opening, int $amortisation = 0, string $name = 'Part'): MortgagePart
{
    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => $name, 'opening_month' => $opening, 'opening_balance_minor' => $balance]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => $opening, 'rate' => '3.0000', 'monthly_amortisation_minor' => $amortisation]);

    return $part;
}

/**
 * What the advisor says on a day.
 */
function adviceOn(Mortgage $mortgage, string $today = '2026-12-17'): AmortisationStatus
{
    return resolve(AmortisationAdvisor::class)->status($mortgage->fresh(), CarbonImmutable::parse($today));
}

/**
 * A rule generation of the household: the bands as threshold => percent.
 *
 * @param  array<string, string>  $bands
 */
function ruleGeneration(Household $household, string $from, array $bands): void
{
    foreach ($bands as $threshold => $percent) {
        AmortisationRule::factory()->for($household)->create(['valid_from' => $from, 'ltv_over_percent' => (string) $threshold, 'required_percent' => $percent, 'source' => 'test']);
    }
}

it('requires two percent above seventy percent loan to value', function (): void {
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 400000000, '2026-12-01');

    $status = adviceOn($this->mortgage);

    expect($status->ltvPercent)->toBe('80.00')
        ->and($status->requiredPercent)->toBe('2.00')
        ->and($status->peakCredit?->minor)->toBe(400000000)
        ->and($status->requiredYearly->minor)->toBe(8000000)
        ->and($status->requiredYearly->currency)->toBe('SEK')
        ->and($status->exempt)->toBeFalse();
});

it('requires one percent between fifty and seventy', function (): void {
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 300000000, '2026-12-01');

    $status = adviceOn($this->mortgage);

    expect($status->ltvPercent)->toBe('60.00')
        ->and($status->requiredPercent)->toBe('1.00')
        ->and($status->requiredYearly->minor)->toBe(3000000);
});

it('requires nothing at or below fifty', function (): void {
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 250000000, '2026-12-01');

    $status = adviceOn($this->mortgage);

    // Exactly 50.00 is in the band that starts at zero: a band is entered strictly above its edge.
    expect($status->ltvPercent)->toBe('50.00')
        ->and($status->requiredPercent)->toBe('0.00')
        ->and($status->requiredYearly->minor)->toBe(0)
        ->and($status->shortfallYearly->minor)->toBe(0)
        ->and($status->warnings)->not->toContain('below_requirement');
});

it('compares the loan to value exactly at the band edges', function (): void {
    homeValue($this->property, 500000000);
    $part = loanPart($this->mortgage, 350000000, '2026-12-01');

    // Exactly 70.00 % is in the one percent band, not the two percent one.
    $atEdge = adviceOn($this->mortgage);

    expect($atEdge->ltvPercent)->toBe('70.00')
        ->and($atEdge->requiredPercent)->toBe('1.00');

    // One öre more is above 70 %: shown as 70.01 (rounded up, so a shown value above an edge is always above it) and two percent.
    $part->update(['opening_balance_minor' => 350000001]);
    $above = adviceOn($this->mortgage);

    expect($above->ltvPercent)->toBe('70.01')
        ->and($above->requiredPercent)->toBe('2.00');

    // One öre less than 50 %.
    $part->update(['opening_balance_minor' => 250000000]);
    $half = adviceOn($this->mortgage);
    $part->update(['opening_balance_minor' => 250000001]);
    $overHalf = adviceOn($this->mortgage);

    expect($half->requiredPercent)->toBe('0.00')
        ->and($overHalf->requiredPercent)->toBe('1.00')
        ->and($overHalf->ltvPercent)->toBe('50.01');
});

it('bases the amount on the peak credit and not the current balance', function (): void {
    homeValue($this->property, 500000000, '2024-03-01');
    loanPart($this->mortgage, 400000000, '2024-03-01', 2000000);

    $status = adviceOn($this->mortgage);

    // 33 months of 20 000 kr since the purchase month: 4 000 000 kr peak, 3 340 000 kr now, 66.8 %: one percent of the peak.
    expect($status->peakCredit?->minor)->toBe(400000000)
        ->and($status->currentCredit->minor)->toBe(334000000)
        ->and($status->ltvPercent)->toBe('66.80')
        ->and($status->requiredPercent)->toBe('1.00')
        ->and($status->requiredYearly->minor)->toBe(4000000);
});

it('counts a part opened after the valuation in the peak', function (): void {
    homeValue($this->property, 500000000, '2024-03-01');
    loanPart($this->mortgage, 300000000, '2024-03-01', 1000000, 'First');
    loanPart($this->mortgage, 50000000, '2025-06-01', 0, 'Second');

    $status = adviceOn($this->mortgage);

    // The first part has paid 15 months by June 2025 (285 000 000 left), the second adds 50 000 000: the peak is 335 000 000
    // in June 2025, above the 300 000 000 the loan started with. Now: 300 000 000 - 33 x 1 000 000 + 50 000 000 = 317 000 000.
    expect($status->peakCredit?->minor)->toBe(335000000)
        ->and($status->currentCredit->minor)->toBe(317000000);
});

it('lets a revaluation lower the requirement', function (): void {
    homeValue($this->property, 500000000, '2024-03-01');
    loanPart($this->mortgage, 400000000, '2024-03-01');

    $before = adviceOn($this->mortgage, '2026-05-31');

    expect($before->requiredPercent)->toBe('2.00')
        ->and($before->requiredYearly->minor)->toBe(8000000);

    homeValue($this->property, 700000000, '2026-06-01', ValuationKind::Revaluation);
    $after = adviceOn($this->mortgage);

    expect($after->valuation?->minor)->toBe(700000000)
        ->and($after->valuationDate?->toDateString())->toBe('2026-06-01')
        ->and($after->ltvPercent)->toBe('57.15')
        ->and($after->requiredPercent)->toBe('1.00')
        ->and($after->requiredYearly->minor)->toBe(4000000);
});

it('measures the peak from the month of the latest valuation', function (): void {
    homeValue($this->property, 500000000, '2024-03-01');
    $part = loanPart($this->mortgage, 400000000, '2024-03-01', 0);
    // A lump sum in the baseline and a revaluation later: the peak is that since the revaluation, not the older one.
    $this->mortgage->baseline()->update(['assumptions' => [['type' => 'lump_sum', 'part_id' => $part->id, 'month' => '2025-01-01', 'amount_minor' => 100000000]]]);
    homeValue($this->property, 600000000, '2026-02-01', ValuationKind::Revaluation);

    $status = adviceOn($this->mortgage);

    expect($status->peakCredit?->minor)->toBe(300000000)
        ->and($status->currentCredit->minor)->toBe(300000000);
});

it('ignores an estimate valuation', function (): void {
    homeValue($this->property, 500000000, '2024-03-01');
    homeValue($this->property, 1000000000, '2026-06-01', ValuationKind::Estimate);
    loanPart($this->mortgage, 360000000, '2026-12-01', 0);

    $status = adviceOn($this->mortgage);

    // The estimate would put the loan to value at 36 %: it counts neither now nor in what lies ahead.
    expect($status->valuation?->minor)->toBe(500000000)
        ->and($status->valuationDate?->toDateString())->toBe('2024-03-01')
        ->and($status->ltvPercent)->toBe('72.00')
        ->and($status->requiredPercent)->toBe('2.00')
        ->and($status->crossings)->toBe([]);
});

it('shows nothing for an exempt mortgage', function (): void {
    $this->mortgage->update(['exempt_from_requirement' => true]);
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 400000000, '2026-12-01');

    $status = adviceOn($this->mortgage);

    expect($status->exempt)->toBeTrue()
        ->and($status->requiredPercent)->toBe('0.00')
        ->and($status->requiredYearly->minor)->toBe(0)
        ->and($status->shortfallYearly->minor)->toBe(0)
        ->and($status->crossings)->toBe([])
        ->and($status->warnings)->toBe([])
        ->and($status->currentCredit->minor)->toBe(400000000);
});

it('warns when the planned amortisation is below the requirement', function (): void {
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 400000000, '2026-12-01', 500000);

    $status = adviceOn($this->mortgage);

    // 12 x 5 000 kr = 60 000 kr planned against 80 000 kr required.
    expect($status->plannedYearly->minor)->toBe(6000000)
        ->and($status->requiredYearly->minor)->toBe(8000000)
        ->and($status->shortfallYearly->minor)->toBe(2000000)
        ->and($status->warnings)->toBe(['below_requirement']);
});

it('does not warn when the planned amortisation meets the requirement', function (): void {
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 400000000, '2026-12-01', 700000);

    $status = adviceOn($this->mortgage);

    // 12 x 7 000 kr = 84 000 kr; the balance stays above 70 % for the year, so the requirement is the same 80 000 kr.
    expect($status->plannedYearly->minor)->toBe(8400000)
        ->and($status->shortfallYearly->minor)->toBe(0)
        ->and($status->warnings)->toBe([]);
});

it('counts a lump sum as planned amortisation', function (): void {
    homeValue($this->property, 500000000);
    $part = loanPart($this->mortgage, 400000000, '2026-12-01', 500000);
    $this->mortgage->baseline()->update(['assumptions' => [
        ['type' => 'lump_sum', 'part_id' => $part->id, 'month' => '2027-03-01', 'amount_minor' => 3000000],
        ['type' => 'lump_sum', 'part_id' => $part->id, 'month' => '2027-12-01', 'amount_minor' => 9000000],
    ]]);

    // The window is December 2026 to November 2027: the March lump sum counts, the one in December 2027 does not.
    expect(adviceOn($this->mortgage)->plannedYearly->minor)->toBe(9000000);
});

it('lists the month the loan to value crosses a band', function (): void {
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 360000000, '2026-12-01', 5000000);

    $status = adviceOn($this->mortgage);

    // 5 000 000 kr home, 3 600 000 kr loan paid down 50 000 kr a month: 70 % (3 500 000 kr) is not above 70, so the one percent
    // band starts in February 2027; 50 % (2 500 000 kr) in October 2028.
    expect($status->ltvPercent)->toBe('72.00')
        ->and($status->crossings)->toBe([
            ['month' => '2027-02', 'threshold' => '70.00', 'new_required_percent' => '1.00'],
            ['month' => '2028-10', 'threshold' => '50.00', 'new_required_percent' => '0.00'],
        ])
        ->and($status->warnings)->toBe(['crossing_ahead']);
});

it('only warns about a crossing within the coming year', function (): void {
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 360000000, '2026-12-01', 100000);

    $status = adviceOn($this->mortgage);

    // 3 600 000 kr paid down 1 000 kr a month reaches 70 % in 2035: listed, but not a warning.
    expect($status->crossings)->not->toBe([])
        ->and($status->crossings[0]['threshold'])->toBe('70.00')
        ->and($status->warnings)->not->toContain('crossing_ahead');
});

it('does not let an assumed value move the crossings', function (): void {
    homeValue($this->property, 500000000, '2020-01-01');
    loanPart($this->mortgage, 360000000, '2026-12-01');
    $this->mortgage->baseline()->update(['assumptions' => [
        // A growth anchored in the past would lift the value by about a fifth by 2027, and a drop later would push it up again.
        ['type' => 'valuation', 'from_month' => '2020-01-01', 'amount_minor' => null, 'annual_growth_percent' => '3'],
        ['type' => 'valuation', 'from_month' => '2027-03-01', 'amount_minor' => 300000000, 'annual_growth_percent' => null],
    ]]);

    $status = adviceOn($this->mortgage);

    // The credit does not change and the valuation is the stored one: 72 %, two percent, no crossing, nothing to warn about.
    expect($status->ltvPercent)->toBe('72.00')
        ->and($status->requiredPercent)->toBe('2.00')
        ->and($status->crossings)->toBe([])
        ->and($status->warnings)->not->toContain('crossing_ahead');
});

it('follows the lump sums and amortisation of the baseline in the crossings', function (): void {
    homeValue($this->property, 500000000);
    $part = loanPart($this->mortgage, 360000000, '2026-12-01');
    $this->mortgage->baseline()->update(['assumptions' => [
        ['type' => 'lump_sum', 'part_id' => $part->id, 'month' => '2027-03-01', 'amount_minor' => 20000000],
    ]]);

    // 3 600 000 kr less a lump sum of 200 000 kr in March: 68 % from April.
    expect(adviceOn($this->mortgage)->crossings)->toBe([['month' => '2027-04', 'threshold' => '70.00', 'new_required_percent' => '1.00']]);
});

it('is no crossing when the next band requires the same percent', function (): void {
    AmortisationRule::query()->where('household_id', $this->household->id)->get()->each->delete();
    ruleGeneration($this->household, '2026-04-01', ['0' => '0', '50' => '2', '70' => '2']);
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 360000000, '2026-12-01', 5000000);

    // 70 % is passed in February 2027 with two percent on both sides: no crossing. 50 % is passed in October 2028.
    expect(adviceOn($this->mortgage)->crossings)->toBe([['month' => '2028-10', 'threshold' => '50.00', 'new_required_percent' => '0.00']]);
});

it('picks the rule generation in force on the date', function (): void {
    AmortisationRule::query()->where('household_id', $this->household->id)->delete();
    ruleGeneration($this->household, '2016-06-01', ['0' => '0', '50' => '1', '70' => '2']);
    ruleGeneration($this->household, '2026-04-01', ['0' => '0', '50' => '2', '70' => '3']);
    homeValue($this->property, 500000000, '2024-03-01');
    loanPart($this->mortgage, 400000000, '2024-03-01');

    expect(adviceOn($this->mortgage, '2026-03-31')->requiredPercent)->toBe('2.00')
        ->and(adviceOn($this->mortgage, '2026-04-01')->requiredPercent)->toBe('3.00')
        ->and(adviceOn($this->mortgage, '2030-01-01')->requiredPercent)->toBe('3.00');
});

it('falls back to the earlier generation when the later one is gone', function (): void {
    AmortisationRule::query()->where('household_id', $this->household->id)->delete();
    ruleGeneration($this->household, '2016-06-01', ['0' => '0', '50' => '1', '70' => '2']);
    ruleGeneration($this->household, '2026-04-01', ['0' => '0', '70' => '5']);
    homeValue($this->property, 500000000, '2024-03-01');
    loanPart($this->mortgage, 400000000, '2024-03-01');

    expect(adviceOn($this->mortgage)->requiredPercent)->toBe('5.00');

    AmortisationRule::query()->where('household_id', $this->household->id)->where('valid_from', '2026-04-01')->get()->each->delete();

    expect(adviceOn($this->mortgage)->requiredPercent)->toBe('2.00');
});

it('requires nothing and says so when no rule is in force', function (): void {
    AmortisationRule::query()->where('household_id', $this->household->id)->get()->each->delete();
    homeValue($this->property, 500000000, '2024-03-01');
    loanPart($this->mortgage, 400000000, '2024-03-01');

    $status = adviceOn($this->mortgage);

    expect($status->requiredPercent)->toBe('0.00')
        ->and($status->requiredYearly->minor)->toBe(0)
        ->and($status->shortfallYearly->minor)->toBe(0)
        ->and($status->crossings)->toBe([])
        ->and($status->warnings)->toBe(['no_rule']);
});

it('requires nothing and flags it when no band covers the loan to value', function (): void {
    AmortisationRule::query()->where('household_id', $this->household->id)->get()->each->delete();
    ruleGeneration($this->household, '2026-04-01', ['50' => '1', '70' => '2']);
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 200000000, '2026-12-01');

    $status = adviceOn($this->mortgage);

    // 40 % is below the lowest band, and no row of zero covers it: nothing is required, which is said and not silent.
    expect($status->requiredPercent)->toBe('0.00')
        ->and($status->warnings)->toBe(['no_band']);
});

it('flags a generation of only one band as incomplete', function (): void {
    AmortisationRule::query()->where('household_id', $this->household->id)->get()->each->delete();
    ruleGeneration($this->household, '2026-04-01', ['0' => '0', '50' => '1', '70' => '2']);
    // A change posted band by band: so far only the 70 band of 2026-12-01 is there, and it replaces the whole generation.
    ruleGeneration($this->household, '2026-12-01', ['70' => '3']);
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 300000000, '2026-12-01');

    $status = adviceOn($this->mortgage);

    // 60 % was one percent; the incomplete generation says 0, and flags it.
    expect($status->ltvPercent)->toBe('60.00')
        ->and($status->requiredPercent)->toBe('0.00')
        ->and($status->warnings)->toBe(['no_band']);
});

it('flags a generation with no band from zero even when the loan to value is covered', function (): void {
    AmortisationRule::query()->where('household_id', $this->household->id)->get()->each->delete();
    ruleGeneration($this->household, '2026-04-01', ['50' => '1', '70' => '2']);
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 400000000, '2026-12-01', 700000);

    $status = adviceOn($this->mortgage);

    expect($status->requiredPercent)->toBe('2.00')
        ->and($status->warnings)->toBe(['no_band']);
});

it('does not flag a complete generation', function (): void {
    homeValue($this->property, 500000000);

    foreach (['250000000', '300000000', '400000000'] as $balance) {
        $this->mortgage->parts()->delete();
        loanPart($this->mortgage, (int) $balance, '2026-12-01', 1000000);

        expect(adviceOn($this->mortgage)->warnings)->not->toContain('no_band');
    }

    // Nor a generation of its own that has the band from zero.
    AmortisationRule::query()->where('household_id', $this->household->id)->get()->each->delete();
    ruleGeneration($this->household, '2026-04-01', ['0' => '1', '80' => '3']);

    expect(adviceOn($this->mortgage)->warnings)->not->toContain('no_band');
});

it('lets the band of edge zero cover a loan to value of zero', function (): void {
    AmortisationRule::query()->where('household_id', $this->household->id)->get()->each->delete();
    ruleGeneration($this->household, '2026-04-01', ['0' => '4', '50' => '6']);
    homeValue($this->property, 500000000);

    // No loan at all is 0 % of the value, and no edge is strictly below it: the row of edge zero still covers it.
    expect(adviceOn($this->mortgage)->requiredPercent)->toBe('4.00');
});

it('warns when there is no valuation', function (): void {
    loanPart($this->mortgage, 400000000, '2026-12-01');
    homeValue($this->property, 600000000, '2026-06-01', ValuationKind::Estimate);

    $status = adviceOn($this->mortgage);

    expect($status->valuation)->toBeNull()
        ->and($status->valuationDate)->toBeNull()
        ->and($status->ltvPercent)->toBeNull()
        ->and($status->peakCredit)->toBeNull()
        ->and($status->currentCredit->minor)->toBe(400000000)
        ->and($status->requiredPercent)->toBe('0.00')
        ->and($status->requiredYearly->minor)->toBe(0)
        ->and($status->crossings)->toBe([])
        ->and($status->warnings)->toBe(['no_valuation']);
});

it('says there is no rule together with there being no valuation', function (): void {
    AmortisationRule::query()->where('household_id', $this->household->id)->get()->each->delete();
    loanPart($this->mortgage, 400000000, '2026-12-01');

    expect(adviceOn($this->mortgage)->warnings)->toBe(['no_valuation', 'no_rule']);
});

it('ignores a valuation that lies in the future', function (): void {
    loanPart($this->mortgage, 400000000, '2026-12-01');
    homeValue($this->property, 500000000, '2026-12-18');

    expect(adviceOn($this->mortgage)->warnings)->toBe(['no_valuation']);
});

it('warns when the valuation is five years old', function (): void {
    homeValue($this->property, 800000000, '2021-12-17');
    loanPart($this->mortgage, 400000000, '2021-12-01');

    expect(adviceOn($this->mortgage)->warnings)->toContain('valuation_old')
        ->and(adviceOn($this->mortgage, '2026-12-16')->warnings)->not->toContain('valuation_old');
});

it('shows the credit of the current month for a mortgage with no part', function (): void {
    homeValue($this->property, 500000000);

    $status = adviceOn($this->mortgage);

    expect($status->currentCredit->minor)->toBe(0)
        ->and($status->ltvPercent)->toBe('0.00')
        ->and($status->requiredPercent)->toBe('0.00')
        ->and($status->peakCredit?->minor)->toBe(0)
        ->and($status->plannedYearly)->toEqual(Money::zero('SEK'));
});

it('uses what the bank reported in the credit', function (): void {
    homeValue($this->property, 500000000, '2026-08-01');
    $part = loanPart($this->mortgage, 400000000, '2026-08-01', 1000000);
    $part->actuals()->create(['month' => '2026-08-01', 'interest_minor' => 900000, 'amortisation_minor' => 5000000]);

    // August's reported amortisation is 50 000 kr instead of the planned 10 000: September starts 40 000 kr lower.
    $status = adviceOn($this->mortgage, '2026-09-10');

    expect($status->currentCredit->minor)->toBe(395000000)
        ->and($status->peakCredit?->minor)->toBe(400000000);
});

it('does not write when it advises', function (): void {
    homeValue($this->property, 500000000);
    loanPart($this->mortgage, 400000000, '2026-12-01', 500000);
    $audits = Audit::query()->count();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = mb_strtolower(mb_substr(mb_trim($query->sql), 0, 6));
    });

    adviceOn($this->mortgage);

    expect(array_diff(array_unique($statements), ['select']))->toBe([])
        ->and(Audit::query()->count())->toBe($audits);
});

it('loads the mortgage once and runs no query per month', function (): void {
    homeValue($this->property, 500000000, '2016-06-01');
    loanPart($this->mortgage, 400000000, '2016-06-01', 100000);
    loanPart($this->mortgage, 100000000, '2020-01-01', 50000, 'Second');
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    adviceOn($this->mortgage);

    // The mortgage, the household, the parts and terms, the valuations (twice: the projector's and the advisor's), the actuals,
    // the scenarios and the rules: a fixed handful, whatever the number of months.
    expect($queries)->toBeLessThan(20);
});

it('takes the credit from the balance the projection shows', function (): void {
    homeValue($this->property, 500000000, '2024-03-01');
    loanPart($this->mortgage, 400000000, '2024-03-01', 2000000);
    $totals = MortgageProjector::for($this->mortgage)->project()->totals();
    // The balance at the end of November is the balance at the start of December.
    $november = collect($totals)->first(fn (array $row): bool => $row['month']->format('Y-m') === '2026-11');

    expect($november)->not->toBeNull()
        ->and(adviceOn($this->mortgage)->currentCredit->minor)->toBe($november['balance']->minor);
});
