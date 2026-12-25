<?php

declare(strict_types=1);

use App\Households\Household;
use App\Mortgage\Assumption;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Mortgage\MortgagePartTerm;
use App\Mortgage\MortgageProjector;
use App\Mortgage\MortgageScenario;
use App\Mortgage\ProjectedActual;
use App\Mortgage\ProjectedMonth;
use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->household = Household::factory()->create(['base_currency' => 'SEK']);
    $this->mortgage = Mortgage::factory()->for($this->household)->create();
});

/**
 * A part of the mortgage with its first term.
 */
function projectedPart(Mortgage $mortgage, int $balance, string $rate, int $amortisation, string $opening = '2026-08-01', string $name = 'Part'): MortgagePart
{
    $part = MortgagePart::factory()->for($mortgage, 'mortgage')->create(['name' => $name, 'opening_month' => $opening, 'opening_balance_minor' => $balance]);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => $opening, 'rate' => $rate, 'monthly_amortisation_minor' => $amortisation]);

    return $part;
}

/**
 * A scenario with these assumptions, stored as the API would.
 *
 * @param  list<array<string, int|string|null>>  $assumptions
 */
function projectedScenario(Mortgage $mortgage, array $assumptions, string $name = 'What if'): MortgageScenario
{
    return MortgageScenario::factory()->for($mortgage, 'mortgage')->withAssumptions($assumptions)->create(['name' => $name]);
}

it('computes interest on the start of month balance', function (): void {
    projectedPart($this->mortgage, 247000000, '2.9500', 475000);

    $months = MortgageProjector::for($this->mortgage)->project()->months;

    // 2 470 000 kr at 2.95 %: 6 072,08 kr in month one (6 072 kr in whole kronor), then on 2 465 250 kr 6 060,41 kr (6 060 kr).
    expect($months[0]->balanceStart->minor)->toBe(247000000)
        ->and($months[0]->interest->minor)->toBe(607208)
        ->and($months[0]->amortisation->minor)->toBe(475000)
        ->and($months[0]->balanceEnd->minor)->toBe(246525000)
        ->and($months[0]->rate)->toBe('2.9500')
        ->and($months[0]->actual)->toBeFalse()
        ->and($months[1]->balanceStart->minor)->toBe(246525000)
        ->and($months[1]->interest->minor)->toBe(606041)
        ->and($months[1]->month->toDateString())->toBe('2026-09-01')
        ->and($months[0]->interest->currency)->toBe('SEK');
});

it('rounds the interest half up once', function (): void {
    // 60 x 10 % / 12 = 0.5 öre exactly, which becomes 1.
    projectedPart($this->mortgage, 60, '10.0000', 0);

    $months = MortgageProjector::for($this->mortgage)->project(null, CarbonImmutable::parse('2026-08-01'))->months;

    expect($months[0]->interest->minor)->toBe(1);
});

it('amortises only what is left in the last month and ends at zero', function (): void {
    projectedPart($this->mortgage, 1000000, '2.9500', 475000);

    $projection = MortgageProjector::for($this->mortgage)->project();

    expect($projection->months)->toHaveCount(3)
        ->and(array_map(fn (ProjectedMonth $row): int => $row->amortisation->minor, $projection->months))->toBe([475000, 475000, 50000])
        ->and(array_map(fn (ProjectedMonth $row): int => $row->balanceEnd->minor, $projection->months))->toBe([525000, 50000, 0])
        ->and($projection->payoffMonth()?->toDateString())->toBe('2026-10-01');

    foreach ($projection->months as $row) {
        expect($row->balanceEnd->minor)->toBeGreaterThanOrEqual(0)
            ->and($row->balanceStart->minus($row->lumpSum)->minus($row->amortisation)->equals($row->balanceEnd))->toBeTrue();
    }
});

it('applies a rate change from its month only', function (): void {
    projectedPart($this->mortgage, 247000000, '2.9500', 475000);
    $projector = MortgageProjector::for($this->mortgage);
    $baseline = $projector->project()->months;

    $changed = $projector->project(projectedScenario($this->mortgage, [
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2026-10-01', 'rate' => '5', 'delta' => null],
    ]))->months;

    expect($changed[0]->interest->minor)->toBe($baseline[0]->interest->minor)
        ->and($changed[1]->interest->minor)->toBe($baseline[1]->interest->minor)
        ->and($changed[1]->rate)->toBe('2.9500')
        ->and($changed[2]->rate)->toBe('5.0000')
        // 2 460 500 kr at 5 %: 10 252,08 kr.
        ->and($changed[2]->interest->minor)->toBe(1025208);

    $delta = $projector->project(projectedScenario($this->mortgage, [
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2026-09-01', 'rate' => null, 'delta' => '0.5'],
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2026-11-01', 'rate' => null, 'delta' => '0.25'],
    ], 'Delta'))->months;

    expect($delta[0]->rate)->toBe('2.9500')
        ->and($delta[1]->rate)->toBe('3.4500')
        ->and($delta[2]->rate)->toBe('3.4500')
        ->and($delta[3]->rate)->toBe('3.7000');
});

it('holds a changed rate to 0 and 100 percent', function (): void {
    projectedPart($this->mortgage, 1000000, '2.9500', 100000);
    $projector = MortgageProjector::for($this->mortgage);

    $low = $projector->project(projectedScenario($this->mortgage, [
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2026-08-01', 'rate' => null, 'delta' => '-5'],
    ], 'Low'))->months;
    $high = $projector->project(projectedScenario($this->mortgage, [
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2026-08-01', 'rate' => null, 'delta' => '99'],
    ], 'High'))->months;

    expect($low[0]->rate)->toBe('0.0000')
        ->and($low[0]->interest->minor)->toBe(0)
        ->and($high[0]->rate)->toBe('100.0000')
        // 10 000 kr at 100 %: 833,33 kr a month.
        ->and($high[0]->interest->minor)->toBe(83333);
});

it('handles a rate of zero', function (): void {
    projectedPart($this->mortgage, 1200000, '0.0000', 475000);

    $projection = MortgageProjector::for($this->mortgage)->project();

    expect($projection->totalInterest()->minor)->toBe(0)
        ->and($projection->months)->toHaveCount(3)
        ->and($projection->payoffMonth()?->toDateString())->toBe('2026-10-01');
});

it('applies an amortisation change and a lump sum', function (): void {
    projectedPart($this->mortgage, 247000000, '2.9500', 475000);
    $projector = MortgageProjector::for($this->mortgage);

    $months = $projector->project(projectedScenario($this->mortgage, [
        ['type' => 'amortisation_change', 'part_id' => $this->mortgage->parts()->firstOrFail()->id, 'from_month' => '2026-10-01', 'monthly_amortisation_minor' => 800000],
        ['type' => 'lump_sum', 'part_id' => $this->mortgage->parts()->firstOrFail()->id, 'month' => '2026-09-01', 'amount_minor' => 10000000],
    ]))->months;

    // Month two: 2 465 250 kr, 100 000 kr lump sum first, interest on 2 365 250 kr, then 4 750 kr amortisation.
    expect($months[1]->balanceStart->minor)->toBe(246525000)
        ->and($months[1]->lumpSum->minor)->toBe(10000000)
        ->and($months[1]->interest->minor)->toBe(581457)
        ->and($months[1]->amortisation->minor)->toBe(475000)
        ->and($months[1]->balanceEnd->minor)->toBe(236050000)
        ->and($months[0]->lumpSum->minor)->toBe(0)
        ->and($months[2]->amortisation->minor)->toBe(800000)
        ->and($months[2]->balanceEnd->minor)->toBe(235250000);
});

it('caps a lump sum at the balance', function (): void {
    $part = projectedPart($this->mortgage, 1000000, '2.9500', 475000);

    $projection = MortgageProjector::for($this->mortgage)->project(projectedScenario($this->mortgage, [
        ['type' => 'lump_sum', 'part_id' => $part->id, 'month' => '2026-09-01', 'amount_minor' => 999999999],
        ['type' => 'lump_sum', 'part_id' => $part->id, 'month' => '2026-09-01', 'amount_minor' => 5],
    ]));

    expect($projection->months)->toHaveCount(2)
        ->and($projection->months[1]->lumpSum->minor)->toBe(525000)
        ->and($projection->months[1]->interest->minor)->toBe(0)
        ->and($projection->months[1]->amortisation->minor)->toBe(0)
        ->and($projection->months[1]->balanceEnd->minor)->toBe(0)
        ->and($projection->payoffMonth()?->toDateString())->toBe('2026-09-01');
});

it('handles two parts with different rates and opening months', function (): void {
    $a = projectedPart($this->mortgage, 100000000, '2.0000', 300000, '2026-08-01', 'A');
    $b = projectedPart($this->mortgage, 50000000, '4.0000', 100000, '2026-10-01', 'B');

    $projection = MortgageProjector::for($this->mortgage)->project(null, CarbonImmutable::parse('2026-11-01'));
    $rows = array_map(fn (ProjectedMonth $row): string => $row->month->format('Y-m').':'.$row->partId, $projection->months);

    expect($rows)->toBe(['2026-08:'.$a->id, '2026-09:'.$a->id, '2026-10:'.$a->id, '2026-10:'.$b->id, '2026-11:'.$a->id, '2026-11:'.$b->id]);

    $totals = $projection->totals();

    expect($totals)->toHaveCount(4)
        ->and($totals[0]['interest']->minor)->toBe(166667)
        ->and($totals[2]['month']->toDateString())->toBe('2026-10-01')
        // A: 994 000 kr at 2 % = 1 656,67 kr; B: 500 000 kr at 4 % = 1 666,67 kr.
        ->and($totals[2]['interest']->minor)->toBe(165667 + 166667)
        ->and($totals[2]['amortisation']->minor)->toBe(400000)
        ->and($totals[2]['payment']->minor)->toBe(165667 + 166667 + 400000)
        ->and($totals[2]['balance']->minor)->toBe(99100000 + 49900000)
        ->and($projection->totalInterest()->minor)->toBe(array_sum(array_map(fn (ProjectedMonth $row): int => $row->interest->minor, $projection->months)));
});

it('uses an actual for its month and carries the balance forward', function (): void {
    $part = projectedPart($this->mortgage, 247000000, '2.9500', 475000);
    $projector = MortgageProjector::for($this->mortgage)->withActuals([
        new ProjectedActual($part->id, CarbonImmutable::parse('2026-09-01'), 600000, 500000),
    ]);

    $months = $projector->project()->months;

    expect($months[0]->actual)->toBeFalse()
        ->and($months[0]->interest->minor)->toBe(607208)
        ->and($months[1]->actual)->toBeTrue()
        ->and($months[1]->interest->minor)->toBe(600000)
        ->and($months[1]->amortisation->minor)->toBe(500000)
        ->and($months[1]->balanceEnd->minor)->toBe(246025000)
        ->and($months[2]->actual)->toBeFalse()
        ->and($months[2]->balanceStart->minor)->toBe(246025000)
        ->and($months[2]->interest->minor)->toBe(604811);
});

it('never amortises more than the balance in an actual', function (): void {
    $part = projectedPart($this->mortgage, 1000000, '2.9500', 475000);

    $months = MortgageProjector::for($this->mortgage)
        ->withActuals([new ProjectedActual($part->id, CarbonImmutable::parse('2026-08-01'), 2500, 5000000)])
        ->project()->months;

    expect($months)->toHaveCount(1)
        ->and($months[0]->amortisation->minor)->toBe(1000000)
        ->and($months[0]->balanceEnd->minor)->toBe(0);
});

it('stops at 100 years for a part that never amortises', function (): void {
    projectedPart($this->mortgage, 100000000, '0.0000', 0);

    $projection = MortgageProjector::for($this->mortgage)->project();

    expect($projection->months)->toHaveCount(1200)
        ->and($projection->months[1199]->month->toDateString())->toBe('2126-07-01')
        ->and($projection->months[1199]->balanceEnd->minor)->toBe(100000000)
        ->and($projection->payoffMonth())->toBeNull();
});

it('stops at the month asked for', function (): void {
    projectedPart($this->mortgage, 247000000, '2.9500', 475000);

    $projection = MortgageProjector::for($this->mortgage)->project(null, CarbonImmutable::parse('2026-12-17'));

    expect($projection->months)->toHaveCount(5)
        ->and($projection->months[4]->month->toDateString())->toBe('2026-12-01')
        ->and($projection->payoffMonth())->toBeNull();
});

it('gives sane rows for a part with no balance and a part that opens later', function (): void {
    projectedPart($this->mortgage, 0, '2.9500', 475000, '2026-08-01', 'Empty');
    $late = projectedPart($this->mortgage, 950000, '2.9500', 475000, '2030-01-01', 'Late');

    $projection = MortgageProjector::for($this->mortgage)->project();

    expect($projection->months)->toHaveCount(2)
        ->and($projection->months[0]->partId)->toBe($late->id)
        ->and($projection->months[0]->month->toDateString())->toBe('2030-01-01')
        ->and($projection->payoffMonth()?->toDateString())->toBe('2030-02-01');

    $empty = Mortgage::factory()->for(Household::factory()->create())->create();
    projectedPart($empty, 0, '2.9500', 0);

    expect(MortgageProjector::for($empty)->project()->months)->toBe([])
        ->and(MortgageProjector::for($empty)->project()->payoffMonth())->toBeNull()
        ->and(MortgageProjector::for($empty)->project()->totals())->toBe([])
        ->and(MortgageProjector::for($empty)->project()->totalInterest()->minor)->toBe(0);
});

it('follows a later term from its month and never changes an earlier month', function (): void {
    $part = projectedPart($this->mortgage, 247000000, '2.9500', 475000);
    MortgagePartTerm::factory()->for($part, 'part')->create(['valid_from' => '2026-10-01', 'rate' => '4.0000', 'monthly_amortisation_minor' => 500000]);

    $months = MortgageProjector::for($this->mortgage)->project()->months;

    expect($months[1]->rate)->toBe('2.9500')
        ->and($months[1]->amortisation->minor)->toBe(475000)
        ->and($months[2]->rate)->toBe('4.0000')
        ->and($months[2]->amortisation->minor)->toBe(500000)
        ->and($months[3]->amortisation->minor)->toBe(500000);
});

it('ignores a stored assumption that no longer fits', function (): void {
    $part = projectedPart($this->mortgage, 247000000, '2.9500', 475000);
    $projector = MortgageProjector::for($this->mortgage);
    $baseline = $projector->project(null, CarbonImmutable::parse('2027-01-01'));

    $ignored = $projector->project(projectedScenario($this->mortgage, [
        ['type' => 'lump_sum', 'part_id' => $part->id + 1000, 'month' => '2026-09-01', 'amount_minor' => 10000000],
        ['type' => 'rate_change', 'part_id' => 99999, 'from_month' => '2026-09-01', 'rate' => '9', 'delta' => null],
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2026-09-01', 'rate' => '9', 'delta' => '1'],
        ['type' => 'rate_change', 'part_id' => null, 'from_month' => '2026-09-15', 'rate' => '9', 'delta' => null],
        ['type' => 'lump_sum', 'part_id' => $part->id, 'month' => '2026-09-01', 'amount_minor' => -5],
        ['type' => 'nonsense'],
        ['type' => 'amortisation_change', 'part_id' => 'abc', 'from_month' => '2026-09-01', 'monthly_amortisation_minor' => 1],
        'text',
    ]), CarbonImmutable::parse('2027-01-01'));

    expect($ignored->months)->toEqual($baseline->months)
        ->and(Assumption::listFrom('not a list'))->toBe([]);
});

it('knows what the home is worth under a scenario', function (): void {
    $projector = MortgageProjector::for($this->mortgage);

    expect($projector->project()->valuationAt(CarbonImmutable::parse('2026-08-01')))->toBeNull();

    $property = Property::factory()->for($this->household)->create();
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2026-08-15', 'amount_minor' => 500000000, 'kind' => 'purchase']);
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2027-02-10', 'amount_minor' => 520000000, 'kind' => 'revaluation']);

    $projector = MortgageProjector::for($this->mortgage);
    $baseline = $projector->project();

    expect($baseline->valuationAt(CarbonImmutable::parse('2026-07-01')))->toBeNull()
        ->and($baseline->valuationAt(CarbonImmutable::parse('2026-08-01'))?->minor)->toBe(500000000)
        ->and($baseline->valuationAt(CarbonImmutable::parse('2027-02-01'))?->minor)->toBe(520000000)
        ->and($baseline->valuationAt(CarbonImmutable::parse('2027-02-20'))?->currency)->toBe('SEK');

    $scenario = $projector->project(projectedScenario($this->mortgage, [
        ['type' => 'valuation', 'from_month' => '2027-06-01', 'amount_minor' => null, 'annual_growth_percent' => '6'],
        ['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => 600000000, 'annual_growth_percent' => null],
        ['type' => 'valuation', 'from_month' => '2028-06-01', 'amount_minor' => 1, 'annual_growth_percent' => null],
    ]));

    // The entries apply in month order: 6 million kr from January 2027, grown 6 % a year (0,5 % a month) from June 2027.
    expect($scenario->valuationAt(CarbonImmutable::parse('2026-12-01'))?->minor)->toBe(500000000)
        ->and($scenario->valuationAt(CarbonImmutable::parse('2027-05-01'))?->minor)->toBe(600000000)
        ->and($scenario->valuationAt(CarbonImmutable::parse('2027-06-01'))?->minor)->toBe(600000000)
        ->and($scenario->valuationAt(CarbonImmutable::parse('2027-07-01'))?->minor)->toBe(603000000)
        ->and($scenario->valuationAt(CarbonImmutable::parse('2028-06-01'))?->minor)->toBe(1)
        // 600 000 000 x 1.005 ^ 11 = 633 837 499,6 (rounded half up)
        ->and($scenario->valuationAt(CarbonImmutable::parse('2028-05-01'))?->minor)->toBe(633837500);
});

it('keeps a growing valuation within the largest amount', function (): void {
    $property = Property::factory()->for($this->household)->create();
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2026-08-01', 'amount_minor' => 500000000000, 'kind' => 'purchase']);

    $scenario = projectedScenario($this->mortgage, [
        ['type' => 'valuation', 'from_month' => '2026-08-01', 'amount_minor' => null, 'annual_growth_percent' => '100'],
    ]);

    expect(MortgageProjector::for($this->mortgage)->project($scenario)->valuationAt(CarbonImmutable::parse('2100-12-01'))?->minor)->toBe(1_000_000_000_000);
});

it('is deterministic and runs no queries after loading', function (): void {
    $a = projectedPart($this->mortgage, 247000000, '2.9500', 475000, '2026-08-01', 'A');
    projectedPart($this->mortgage, 100000000, '2.5000', 200000, '2027-01-01', 'B');
    $scenario = projectedScenario($this->mortgage, [
        ['type' => 'lump_sum', 'part_id' => $a->id, 'month' => '2027-01-01', 'amount_minor' => 5000000],
        ['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => 700000000, 'annual_growth_percent' => null],
    ]);

    $projector = MortgageProjector::for($this->mortgage);

    DB::enableQueryLog();
    $first = $projector->project($scenario);
    $second = $projector->project($scenario);
    $baseline = $projector->project();
    $first->totals();
    $first->payoffMonth();
    $first->valuationAt(CarbonImmutable::parse('2030-01-01'));

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toBe([])
        ->and($first->months)->toEqual($second->months)
        ->and($first->totals())->toEqual($second->totals())
        ->and($baseline->months)->not->toEqual($first->months);

    expect(MortgageProjector::for($this->mortgage)->project($scenario)->months)->toEqual($first->months);
});

it('answers an unsaved baseline for a mortgage that has none, and writes nothing', function (): void {
    projectedPart($this->mortgage, 1000000, '2.9500', 475000);
    DB::table('mortgage_scenarios')->where('mortgage_id', $this->mortgage->id)->delete();

    $projector = MortgageProjector::for($this->mortgage->fresh());

    expect($projector->baseline()->is_baseline)->toBeTrue()
        ->and($projector->baseline()->exists)->toBeFalse()
        ->and($projector->baseline()->id)->toBeNull()
        ->and($projector->baseline()->name)->toBe('Baseline')
        ->and($projector->project()->months)->toHaveCount(3)
        ->and(DB::table('mortgage_scenarios')->count())->toBe(0);

    // A write that needs the row makes it, once.
    $made = $this->mortgage->fresh()->ensureBaseline();

    expect($made->exists)->toBeTrue()
        ->and($made->is_baseline)->toBeTrue()
        ->and($this->mortgage->fresh()->ensureBaseline()->id)->toBe($made->id)
        ->and(DB::table('mortgage_scenarios')->count())->toBe(1);
});

/**
 * The rules of the projector written out the slow way, with integers only (ten thousandths of a percent, minor units): every
 * month looks at every assumption. Returns the rows as strings to compare.
 *
 * @param  list<array{id: int, opening: string, balance: int, terms: list<array{from: string, rate: int, amortisation: int}>}>  $parts
 * @param  list<array<string, int|string|null>>  $assumptions
 * @return list<string>
 */
function referenceRows(array $parts, array $assumptions, string $until): array
{
    $known = array_column($parts, 'id');
    $assumptions = array_values(array_filter($assumptions, fn (array $a): bool => ! isset($a['part_id']) || in_array($a['part_id'], $known, true)));
    usort($assumptions, fn (array $a, array $b): int => strcmp((string) ($a['from_month'] ?? $a['month']), (string) ($b['from_month'] ?? $b['month'])));
    $rows = [];

    foreach ($parts as $order => $part) {
        $balance = $part['balance'];
        $first = $part['terms'][0]['from'];
        $start = CarbonImmutable::parse(max($part['opening'], $first));

        for ($i = 0; $i < 1200 && $balance > 0; $i++) {
            $month = $start->addMonthsNoOverflow($i);

            if ($month->toDateString() > $until) {
                break;
            }

            $date = $month->toDateString();
            $term = null;

            foreach ($part['terms'] as $candidate) {
                if ($candidate['from'] <= $date) {
                    $term = $candidate;
                }
            }

            $rate = $term['rate'];
            $planned = $term['amortisation'];
            $lump = 0;

            foreach ($assumptions as $a) {
                $applies = ! isset($a['part_id']) || $a['part_id'] === $part['id'];

                if ($a['type'] === 'rate_change' && $applies && $a['from_month'] <= $date) {
                    $rate = $a['rate'] !== null ? (int) round((float) $a['rate'] * 10000) : $rate + (int) round((float) $a['delta'] * 10000);
                }

                if ($a['type'] === 'amortisation_change' && $applies && $a['from_month'] <= $date) {
                    $planned = $a['monthly_amortisation_minor'];
                }

                if ($a['type'] === 'lump_sum' && $applies && $a['month'] === $date) {
                    $lump += $a['amount_minor'];
                }
            }

            $rate = max(0, min(1000000, $rate));
            $lump = min($lump, $balance);
            $after = $balance - $lump;
            $interest = intdiv(2 * $after * $rate + 12000000, 24000000);
            $amortisation = min($planned, $after);
            $end = $after - $amortisation;
            $rows[] = implode('|', [$date, $order, $balance, $lump, $interest, $amortisation, $end, sprintf('%d.%04d', intdiv($rate, 10000), $rate % 10000)]);
            $balance = $end;
        }
    }

    usort($rows, fn (string $a, string $b): int => [substr($a, 0, 10), (int) explode('|', $a)[1]] <=> [substr($b, 0, 10), (int) explode('|', $b)[1]]);

    return $rows;
}

it('gives the same rows as the rules written out the slow way, over many random scenarios', function (): void {
    $a = projectedPart($this->mortgage, 247000000, '2.9500', 475000, '2026-08-01', 'A');
    MortgagePartTerm::factory()->for($a, 'part')->create(['valid_from' => '2027-03-01', 'rate' => '4.1000', 'monthly_amortisation_minor' => 500000]);
    $b = projectedPart($this->mortgage, 100000000, '2.5000', 200000, '2026-10-01', 'B');
    $c = projectedPart($this->mortgage, 5000000, '1.0000', 300000, '2027-01-01', 'C');
    $parts = [
        ['id' => $a->id, 'opening' => '2026-08-01', 'balance' => 247000000, 'terms' => [['from' => '2026-08-01', 'rate' => 29500, 'amortisation' => 475000], ['from' => '2027-03-01', 'rate' => 41000, 'amortisation' => 500000]]],
        ['id' => $b->id, 'opening' => '2026-10-01', 'balance' => 100000000, 'terms' => [['from' => '2026-10-01', 'rate' => 25000, 'amortisation' => 200000]]],
        ['id' => $c->id, 'opening' => '2027-01-01', 'balance' => 5000000, 'terms' => [['from' => '2027-01-01', 'rate' => 10000, 'amortisation' => 300000]]],
    ];
    $projector = MortgageProjector::for($this->mortgage);
    $until = '2031-12-01';
    mt_srand(20261217);
    $ids = [null, $a->id, $b->id, $c->id, 987654];
    $month = fn (): string => CarbonImmutable::parse('2026-06-01')->addMonthsNoOverflow(mt_rand(0, 48))->toDateString();
    $percent = fn (int $min, int $max): string => bcadd(bcdiv((string) mt_rand($min, $max), '10000', 4), '0', 4);
    $checked = 0;

    for ($round = 0; $round < 300; $round++) {
        $assumptions = [];

        for ($n = mt_rand(0, 14); $n > 0; $n--) {
            $assumptions[] = match (mt_rand(0, 3)) {
                0 => ['type' => 'rate_change', 'part_id' => $ids[mt_rand(0, 4)], 'from_month' => $month(), 'rate' => $percent(0, 150000), 'delta' => null],
                1 => ['type' => 'rate_change', 'part_id' => $ids[mt_rand(0, 4)], 'from_month' => $month(), 'rate' => null, 'delta' => $percent(0, 60000) === '0.0000' ? '0.0000' : bcmul($percent(0, 60000), mt_rand(0, 1) === 0 ? '-1' : '1', 4)],
                2 => ['type' => 'amortisation_change', 'part_id' => $ids[mt_rand(1, 4)], 'from_month' => $month(), 'monthly_amortisation_minor' => mt_rand(0, 900000)],
                default => ['type' => 'lump_sum', 'part_id' => $ids[mt_rand(1, 4)], 'month' => $month(), 'amount_minor' => mt_rand(1, 150000000)],
            };
        }

        $rows = array_map(
            fn (ProjectedMonth $row): string => implode('|', [$row->month->toDateString(), array_search($row->partId, array_column($parts, 'id'), true), $row->balanceStart->minor, $row->lumpSum->minor, $row->interest->minor, $row->amortisation->minor, $row->balanceEnd->minor, $row->rate]),
            $projector->project(MortgageScenario::make(['assumptions' => $assumptions]), CarbonImmutable::parse($until))->months,
        );

        expect($rows)->toBe(referenceRows($parts, $assumptions, $until), 'round '.$round.': '.json_encode($assumptions));
        $checked += count($rows);
    }

    expect($checked)->toBeGreaterThan(5000);
});

it('stays quick with many assumptions on many scenarios', function (): void {
    $parts = [];

    foreach ([1 => '2026-08-01', 2 => '2026-10-01', 3 => '2027-01-01'] as $number => $opening) {
        $parts[] = projectedPart($this->mortgage, 100000000 * $number, '3.0000', 0, $opening, 'P'.$number);
    }

    mt_srand(7);
    $scenarios = [];

    for ($s = 0; $s < 6; $s++) {
        $assumptions = [];

        for ($n = 0; $n < 100; $n++) {
            $when = CarbonImmutable::parse('2026-08-01')->addMonthsNoOverflow(mt_rand(0, 600))->toDateString();
            $assumptions[] = match ($n % 4) {
                0 => ['type' => 'rate_change', 'part_id' => null, 'from_month' => $when, 'rate' => null, 'delta' => '0.0100'],
                1 => ['type' => 'rate_change', 'part_id' => $parts[$n % 3]->id, 'from_month' => $when, 'rate' => '2.5000', 'delta' => null],
                2 => ['type' => 'amortisation_change', 'part_id' => $parts[$n % 3]->id, 'from_month' => $when, 'monthly_amortisation_minor' => 0],
                default => ['type' => 'lump_sum', 'part_id' => $parts[$n % 3]->id, 'month' => $when, 'amount_minor' => 1000],
            };
        }

        $scenarios[] = MortgageScenario::make(['assumptions' => $assumptions]);
    }

    $projector = MortgageProjector::for($this->mortgage);
    $without = array_map(fn (): MortgageScenario => MortgageScenario::make(['assumptions' => []]), $scenarios);

    // The yardstick is the same projection without a single assumption, measured here, so a slow machine slows both: what
    // the guard looks for is the cost per assumption growing, not a number of seconds.
    $started = hrtime(true);
    $baselineRows = array_sum(array_map(fn (MortgageScenario $scenario): int => count($projector->project($scenario)->months), $without));
    $baseline = hrtime(true) - $started;

    $started = hrtime(true);
    $rows = array_sum(array_map(fn (MortgageScenario $scenario): int => count($projector->project($scenario)->months), $scenarios));
    $loaded = hrtime(true) - $started;

    // 6 scenarios x 3 parts that never pay off: about 20 000 rows each time. 600 assumptions may cost a little more than the
    // plain run, but a projector that rescans the assumptions for every row or month costs many times as much.
    expect($rows)->toBeGreaterThan(20000)
        ->and($baselineRows)->toBeGreaterThan(20000)
        ->and($loaded)->toBeLessThan($baseline * 5);
});

it('answers the value of the home for every month of a hundred years quickly, and the same in any order', function (): void {
    $property = Property::factory()->for($this->household)->create();
    PropertyValuation::factory()->for($property, 'property')->create(['valued_on' => '2026-08-15', 'amount_minor' => 500000000, 'kind' => 'purchase']);
    $scenario = projectedScenario($this->mortgage, [
        ['type' => 'valuation', 'from_month' => '2027-01-01', 'amount_minor' => null, 'annual_growth_percent' => '3.25'],
        ['type' => 'valuation', 'from_month' => '2060-01-01', 'amount_minor' => null, 'annual_growth_percent' => '-1.5'],
    ]);
    $projector = MortgageProjector::for($this->mortgage);
    $months = [];

    for ($i = 0; $i < 1200; $i++) {
        $months[] = CarbonImmutable::parse('2026-08-01')->addMonthsNoOverflow($i);
    }

    $path = $projector->project($scenario);

    $started = hrtime(true);
    $forward = array_map(fn (CarbonImmutable $month): ?int => $path->valuationAt($month)?->minor, $months);
    $lookups = hrtime(true) - $started;

    // The yardstick is the arithmetic one month needs at least (two big multiplications to move the growth factor on one
    // month), done for each of the 1200 months here, so a slow machine slows both. It is a guard against a gross regression (a lookup that
    // grows with the number of months it has to cross), not a benchmark: it measures about 4 times the yardstick today.
    $started = hrtime(true);
    $factor = '12032500';
    $other = '12000000';

    for ($i = 0; $i < 1200; $i++) {
        $factor = bcmul($factor, '12032500', 0);
        $other = bcmul($other, '12000000', 0);
    }

    $yardstick = hrtime(true) - $started;

    $other = $projector->project($scenario);
    $backward = [];

    foreach (array_reverse($months, true) as $i => $month) {
        $backward[$i] = $other->valuationAt($month)?->minor;
    }

    ksort($backward);

    expect($lookups)->toBeLessThan($yardstick * 15)
        ->and($forward[0])->toBe(500000000)
        // January 2027 (index 5) starts the growth: a month later it is 5 000 000 kr x (1 + 3.25 / 1200), rounded half up.
        ->and($forward[5])->toBe(500000000)
        ->and($forward[6])->toBe(501354167)
        ->and(array_values($backward))->toBe($forward)
        ->and($path->valuationAt($months[0])?->minor)->toBe(500000000);
});
