<?php

declare(strict_types=1);

use App\Costs\LineConverter;
use App\Personal\Debts\CollectedForecast;
use App\Personal\Debts\CollectedProjector;
use App\Personal\Debts\CollectedTerms;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtOutcome;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\DebtProjector;
use App\Personal\Debts\LoanMonth;
use App\Personal\Debts\LoanRate;
use App\Personal\Debts\LoanTerms;
use App\Personal\Debts\PaymentWay;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;

function collectedMonth(string $month): CarbonImmutable
{
    return CarbonImmutable::parse($month.'-01');
}

function samePlan(int $amount = 180000, string $from = '2027-01'): DebtPlan
{
    return new DebtPlan(collectedMonth($from), PaymentWay::Same, $amount, null, PaymentInterval::Month, collectedMonth($from), 0);
}

function minimumPlan(string $from = '2027-01'): DebtPlan
{
    return new DebtPlan(collectedMonth($from), PaymentWay::Minimum, 0, null, PaymentInterval::Month, collectedMonth($from), 0);
}

function loanRate(string $percent, int $minimum, string $from = '2027-01'): LoanRate
{
    return new LoanRate(collectedMonth($from), $percent, $minimum);
}

/**
 * A loan of 40 000 at 14 % from January 2027 with a minimum of 900 unless said.
 *
 * @param  array<string, int>  $balances
 */
function loanA(array $balances = [], string $percent = '14', int $minimum = 90000, ?LoanRate $later = null): LoanTerms
{
    return new LoanTerms('A', ['2027-01' => 4000000, ...$balances], [loanRate($percent, $minimum), ...($later instanceof LoanRate ? [$later] : [])]);
}

/**
 * A loan of 15 000 at 9 % from January 2027 with a minimum of 400 unless said.
 *
 * @param  array<string, int>  $balances
 */
function loanB(array $balances = [], string $percent = '9', int $minimum = 40000): LoanTerms
{
    return new LoanTerms('B', ['2027-01' => 1500000, ...$balances], [loanRate($percent, $minimum)]);
}

/**
 * Lån A and Lån B paid with 1 800 a month unless said.
 *
 * @param  list<DebtPlan>|null  $plans
 * @param  list<LoanTerms>|null  $loans
 * @param  array<string, int>  $paid
 */
function collectedTerms(?array $plans = null, ?array $loans = null, array $paid = [], string $currency = 'SEK'): CollectedTerms
{
    return new CollectedTerms($currency, $loans ?? [loanA(), loanB()], $plans ?? [samePlan()], $paid);
}

function projectCollected(CollectedTerms $terms, string $now = '2027-01'): CollectedForecast
{
    return CollectedProjector::project($terms, collectedMonth($now));
}

/**
 * The number of the payment in a month, the one in January 2027 being the first.
 */
function paymentNumber(?CarbonImmutable $month): ?int
{
    return $month instanceof CarbonImmutable ? ($month->year - 2027) * 12 + $month->month : null;
}

dataset('collected loans', [
    'same 1 800' => fn (): array => [collectedTerms(), 37, 1152039, 172039, ['A' => 35, 'B' => 37]],
    'same 2 500' => fn (): array => [collectedTerms([samePlan(250000)]), 26, 756684, 6684, ['A' => 22, 'B' => 26]],
    'minimum' => fn (): array => [collectedTerms([minimumPlan()]), 64, 1939010, 1102, ['A' => 64, 'B' => 45]],
    'minimum from July' => fn (): array => [collectedTerms([samePlan(), minimumPlan('2027-07')]), 57, 1659453, 51545, ['A' => 57, 'B' => 45]],
    'paid 1 000 in January' => fn (): array => [collectedTerms(paid: ['2027-01' => 100000]), 38, 1187927, 107927, ['A' => 36, 'B' => 38]],
    'paid 0 in January' => fn (): array => [collectedTerms(paid: ['2027-01' => 0]), 39, 1238818, 78818, ['A' => 37, 'B' => 39]],
    'paid 20 000 in January' => fn (): array => [collectedTerms(paid: ['2027-01' => 2000000]), 23, 453679, 173679, ['A' => 18, 'B' => 23]],
    'paid 60 000 in January' => fn (): array => [collectedTerms(paid: ['2027-01' => 6000000]), 1, 57917, 5557917, ['A' => 1, 'B' => 1]],
    'A is 39 500 in February' => fn (): array => [collectedTerms(loans: [loanA(['2027-02' => 3950000]), loanB()]), 38, 1174628, 57961, ['A' => 36, 'B' => 38]],
    'B is 0 in March' => fn (): array => [collectedTerms(loans: [loanA(), loanB(['2027-03' => 0])]), 27, 706812, 84528, ['A' => 27, 'B' => 3]],
    'B is 0 in February and 200 in March' => fn (): array => [collectedTerms(loans: [loanA(), loanB(['2027-02' => 0, '2027-03' => 20000])]), 27, 688944, 57694, ['A' => 27, 'B' => 3]],
    'A has 8 % from July' => fn (): array => [collectedTerms(loans: [loanA(later: loanRate('8', 90000, '2027-07')), loanB()]), 36, 829930, 29930, ['A' => 36, 'B' => 22]],
    'C is added in March' => fn (): array => [collectedTerms(loans: [loanA(), loanB(), new LoanTerms('C', ['2027-03' => 1000000], [loanRate('20', 30000, '2027-03')])]), 47, 1836258, 56258, ['A' => 47, 'B' => 45, 'C' => 27]],
    'both at 10 %' => fn (): array => [collectedTerms(loans: [loanA(percent: '10'), loanB(percent: '10')]), 36, 874268, 74268, ['A' => 33, 'B' => 36]],
    'no minimums' => fn (): array => [collectedTerms(loans: [loanA(minimum: 0), loanB(minimum: 0)]), 37, 1078453, 98453, ['A' => 28, 'B' => 37]],
]);

dataset('collected loans never paid off', [
    'same 500' => fn (): CollectedTerms => collectedTerms([samePlan(50000)]),
    'a minimum below the interest' => fn (): CollectedTerms => collectedTerms([minimumPlan()], [loanA(minimum: 40000), loanB()]),
]);

/**
 * Expects the loans to be the debt in every month, and their shares the payment, and gives the number of months.
 */
function monthsAddingUp(CollectedTerms $terms): int
{
    $forecast = projectCollected($terms);
    $rows = $forecast->whole->rows();
    $sums = array_map(function (DebtMonth $row) use ($forecast, $terms): array {
        $loans = array_filter(array_map(fn (LoanTerms $loan): ?LoanMonth => $forecast->loanIn($loan->id, $row->month), $terms->loans));

        return array_map(array_sum(...), [
            array_column($loans, 'owedMinor'),
            array_column($loans, 'interestMinor'),
            array_column($loans, 'paidMinor'),
            array_column($loans, 'leftMinor'),
        ]);
    }, $rows);

    expect($sums)->toBe(array_map(fn (DebtMonth $row): array => [$row->owedMinor, $row->interestMinor, $row->paidMinor, $row->leftMinor], $rows));

    foreach ($terms->loans as $loan) {
        foreach ($forecast->rowsOf($loan->id) as $month) {
            expect($month->owedMinor + $month->interestMinor - $month->paidMinor)->toBe($month->leftMinor)
                ->and($month->owedMinor)->toBeGreaterThan(0)
                ->and(min($month->paidMinor, $month->leftMinor))->toBeGreaterThanOrEqual(0);
        }
    }

    return count($rows);
}

it('projects loans until all are paid off', function (CollectedTerms $terms, int $payments, int $interest, int $last, array $cleared): void {
    $forecast = projectCollected($terms);
    $rows = $forecast->whole->rows();

    expect($forecast->whole->outcome)->toBe(DebtOutcome::PaidOff)
        ->and($rows)->toHaveCount($payments)
        ->and(array_sum(array_column($rows, 'interestMinor')))->toBe($interest)
        ->and(array_last($rows)?->paidMinor)->toBe($last)
        ->and(paymentNumber($forecast->whole->payoffMonth()))->toBe($payments)
        ->and(array_map(fn (LoanTerms $loan): ?int => paymentNumber($forecast->clearedIn($loan->id)), $terms->loans))->toBe(array_values($cleared));

    if ($terms->paid === []) {
        expect($forecast->whole->payments())->toBe($payments)
            ->and($forecast->whole->interest())->toBe($interest);
    }
})->with('collected loans');

it('adds up in every month', function (CollectedTerms $terms, int $payments): void {
    expect(monthsAddingUp($terms))->toBe($payments);
})->with('collected loans');

it('adds up in every month of loans that are never paid off', function (CollectedTerms $terms): void {
    expect(monthsAddingUp($terms))->toBeGreaterThan(12);
})->with('collected loans never paid off');

it('divides a payment by the highest rate', function (CollectedTerms $terms, string $month, array $a, array $b): void {
    $forecast = projectCollected($terms);
    $share = function (string $loan) use ($forecast, $month): array {
        $row = $forecast->loanIn($loan, collectedMonth($month));

        return [$row?->paidMinor, $row?->leftMinor];
    };

    expect($share('A'))->toBe($a)
        ->and($share('B'))->toBe($b);
})->with([
    'same 1 800' => fn (): array => [collectedTerms(), '2027-01', [140000, 3906667], [40000, 1471250]],
    'same 1 800 when A is cleared' => fn (): array => [collectedTerms(), '2029-11', [133945, 0], [46055, 348147]],
    'minimum when B is cleared' => fn (): array => [collectedTerms([minimumPlan()]), '2030-09', [90000, 1454488], [7908, 0]],
    'paid 1 000' => fn (): array => [collectedTerms(paid: ['2027-01' => 100000]), '2027-01', [88750, 3957917], [11250, 1500000]],
    'paid 0' => fn (): array => [collectedTerms(paid: ['2027-01' => 0]), '2027-01', [0, 4046667], [0, 1511250]],
    'A has 8 % from July' => fn (): array => [collectedTerms(loans: [loanA(later: loanRate('8', 90000, '2027-07')), loanB()]), '2027-07', [90000, 3356234], [90000, 1244165]],
    'a minimum below the interest' => fn (): array => [collectedTerms([minimumPlan()], [loanA(minimum: 40000), loanB()]), '2027-01', [46667, 4000000], [33333, 1477917]],
    'same 500' => fn (): array => [collectedTerms([samePlan(50000)]), '2027-01', [46667, 4000000], [3333, 1507917]],
]);

it('pays the loan added first at the same rate, also when it starts later', function (): void {
    $first = new LoanTerms('A', ['2027-03' => 4000000], [loanRate('10', 0, '2027-03')]);
    $forecast = projectCollected(collectedTerms(loans: [$first, loanB(percent: '10.0', minimum: 0)]));
    $march = collectedMonth('2027-03');

    expect($forecast->loanIn('B', $march)?->paidMinor)->toBe($forecast->loanIn('B', $march)?->interestMinor)
        ->and($forecast->loanIn('A', $march)?->leftMinor)->toBeLessThan(4000000);
});

it('has the sums of the loans in the months of the debt', function (): void {
    $forecast = projectCollected(collectedTerms(paid: ['2027-01' => 6000000]));

    expect($forecast->whole->rows())->toEqual([new DebtMonth(collectedMonth('2027-01'), 5500000, 57917, 0, true, 180000, 5557917, 0)])
        ->and($forecast->rowsOf('A'))->toEqual([new LoanMonth(collectedMonth('2027-01'), 4000000, 46667, 4046667, 0)])
        ->and(projectCollected(collectedTerms())->whole->coveringIn(collectedMonth('2027-02'))?->month->format('Y-m'))->toBe('2027-02');
});

it('plans the minimums of the loans that are not cleared', function (): void {
    $whole = projectCollected(collectedTerms([minimumPlan()]))->whole;

    expect($whole->month(collectedMonth('2027-01'))?->plannedMinor)->toBe(130000)
        ->and($whole->month(collectedMonth('2030-09'))?->plannedMinor)->toBe(97908)
        ->and($whole->month(collectedMonth('2030-10'))?->plannedMinor)->toBe(90000);
});

it('gives everything to the other loan when one is cleared by a balance of nothing', function (): void {
    $forecast = projectCollected(collectedTerms(loans: [loanA(), loanB(['2027-03' => 0])]));

    expect($forecast->clearedIn('B')?->format('Y-m'))->toBe('2027-03')
        ->and($forecast->loanIn('B', collectedMonth('2027-03')))->toBeNull()
        ->and($forecast->loanIn('A', collectedMonth('2027-03'))?->paidMinor)->toBe(180000);
});

it('has only the months in which a loan owes something', function (): void {
    $forecast = projectCollected(collectedTerms(loans: [loanA(), loanB(['2027-02' => 0, '2027-03' => 20000])]));

    expect(array_map(fn (LoanMonth $row): string => $row->month->format('Y-m'), $forecast->rowsOf('B')))->toBe(['2027-01', '2027-03'])
        ->and($forecast->loanIn('A', collectedMonth('2026-12')))->toBeNull()
        ->and($forecast->rowsOf('C'))->toBe([])
        ->and($forecast->loanIn('C', collectedMonth('2027-01')))->toBeNull()
        ->and($forecast->clearedIn('C'))->toBeNull();
});

it('keeps the month of the payment that cleared a loan when a balance of nothing follows', function (): void {
    $forecast = projectCollected(collectedTerms([samePlan(1800000)], [loanA(), loanB(['2027-05' => 0], minimum: 1500000)]));

    expect($forecast->loanIn('B', collectedMonth('2027-02'))?->leftMinor)->toBe(0)
        ->and($forecast->clearedIn('B')?->format('Y-m'))->toBe('2027-02');
});

it('never pays off loans whose payment does not cover the interest', function (CollectedTerms $terms): void {
    $forecast = projectCollected($terms);

    expect($forecast->whole->outcome)->toBe(DebtOutcome::Never)
        ->and($forecast->whole->payoffMonth())->toBeNull()
        ->and($forecast->clearedIn('A'))->toBeNull();
})->with('collected loans never paid off');

it('counts the longest run of loans from the present month', function (): void {
    $terms = collectedTerms([samePlan(57917)]);

    expect(projectCollected($terms)->whole->rows())->toHaveCount(DebtProjector::MAX_MONTHS)
        ->and(projectCollected($terms, '2028-01')->whole->rows())->toHaveCount(DebtProjector::MAX_MONTHS + 12);
});

it('stops before growing loans outgrow an integer', function (): void {
    $forecast = projectCollected(collectedTerms([samePlan(1)], [loanA(percent: '100'), loanB(percent: '100')]));
    $rows = $forecast->whole->rows();

    expect($forecast->whole->outcome)->toBe(DebtOutcome::Never)
        ->and(count($rows))->toBeLessThan(DebtProjector::MAX_MONTHS)
        ->and(max(array_column($rows, 'owedMinor')))->toBeLessThanOrEqual(LineConverter::MAX_BASE_MINOR);
});

it('goes on from a loan added after everything was cleared', function (): void {
    $first = new LoanTerms('A', ['2027-01' => 100000], [loanRate('12', 0)]);
    $added = new LoanTerms('B', ['2027-04' => 200000], [loanRate('12', 0, '2027-04')]);
    $forecast = projectCollected(collectedTerms(loans: [$first, $added]));

    expect($forecast->whole->rows())->toHaveCount(5)
        ->and($forecast->whole->month(collectedMonth('2027-02')))->toEqual(new DebtMonth(collectedMonth('2027-02'), 0, 0, 0, false, 0, 0, 0))
        ->and($forecast->whole->payments())->toBe(3)
        ->and($forecast->whole->payoffMonth()?->format('Y-m'))->toBe('2027-05')
        ->and($forecast->clearedIn('A')?->format('Y-m'))->toBe('2027-01')
        ->and($forecast->clearedIn('B')?->format('Y-m'))->toBe('2027-05');
});

it('has no payment due in a month when no loan owes anything', function (): void {
    $added = new LoanTerms('B', ['2027-05' => 200000], [loanRate('12', 0, '2027-05')]);
    $whole = projectCollected(collectedTerms(loans: [loanA(['2027-03' => 0]), $added]))->whole;

    expect(array_map(fn (DebtMonth $row): array => [$row->month->format('Y-m'), $row->due, $row->plannedMinor], $whole->rows()))->toBe([
        ['2027-01', true, 180000],
        ['2027-02', true, 180000],
        ['2027-03', false, 0],
        ['2027-04', false, 0],
        ['2027-05', true, 180000],
        ['2027-06', true, 22220],
    ])
        ->and($whole->coveringIn(collectedMonth('2027-02'))?->month->format('Y-m'))->toBe('2027-02')
        ->and($whole->coveringIn(collectedMonth('2027-03')))->toBeNull()
        ->and($whole->payments())->toBe(4);
});

it('finds the lowest payment that ends all loans', function (): void {
    $lowest = fn (CollectedTerms $terms, string $now = '2027-01'): ?int => CollectedProjector::lowestPayment($terms, collectedMonth($now));

    expect($lowest(collectedTerms([samePlan(50000)])))->toBe(58000)
        ->and($lowest(collectedTerms([minimumPlan()], [loanA(minimum: 40000), loanB()])))->toBe(58000)
        // A currency without a smaller unit is searched in its own whole units.
        ->and($lowest(collectedTerms([samePlan(50000)], currency: 'JPY')))->toBe(57918)
        ->and($lowest(collectedTerms(loans: [loanA(['2027-01' => 0])])))->toBeNull()
        ->and($lowest(collectedTerms(), '2040-01'))->toBeNull();
});

it('finds a lowest payment for loans that is exact', function (CollectedTerms $terms): void {
    $now = collectedMonth('2027-01');
    $lowest = CollectedProjector::lowestPayment($terms, $now) ?? 0;
    $from = array_find(['2027-01', '2027-02'], fn (string $month): bool => ! isset($terms->paid[$month])) ?? '';
    $outcome = fn (int $amount): DebtOutcome => CollectedProjector::project($terms->withPlan(samePlan($amount, $from), true), $now)->whole->outcome;

    expect($lowest)->toBeGreaterThan(0)
        ->and($outcome($lowest))->toBe(DebtOutcome::PaidOff)
        ->and($outcome($lowest - 100))->toBe(DebtOutcome::Never);
})->with([
    'a later rate' => fn (): CollectedTerms => collectedTerms(loans: [loanA(later: loanRate('25', 90000, '2028-01')), loanB()]),
    'a loan added later' => fn (): CollectedTerms => collectedTerms(loans: [loanA(), new LoanTerms('B', ['2027-06' => 9000000], [loanRate('20', 30000, '2027-06')])]),
    'nothing paid in January' => fn (): CollectedTerms => collectedTerms(paid: ['2027-01' => 0]),
    'the largest debt' => fn (): CollectedTerms => collectedTerms(loans: [loanA(['2027-01' => LineConverter::MAX_BASE_MINOR], percent: '100')]),
]);

it('replaces a plan of collected loans from the same month and later ones when asked', function (): void {
    $terms = collectedTerms([$first = samePlan(1), samePlan(2, '2027-02'), $later = samePlan(3, '2027-03')], paid: ['2027-01' => 5]);
    $new = minimumPlan('2027-02');

    expect($terms->withPlan($new, false)->plans)->toEqualCanonicalizing([$first, $later, $new])
        ->and($terms->withPlan($new, true))->toEqual(new CollectedTerms('SEK', $terms->loans, [$first, $new], ['2027-01' => 5]));
});

it('refuses loans it cannot count', function (CollectedTerms $terms): void {
    projectCollected($terms);
})->with([
    'no loans' => fn (): CollectedTerms => collectedTerms(loans: []),
    'a loan without a balance' => fn (): CollectedTerms => collectedTerms(loans: [loanA(), new LoanTerms('B', [], [loanRate('9', 0)])]),
    'a loan without a rate' => fn (): CollectedTerms => collectedTerms(loans: [loanA(), new LoanTerms('B', ['2027-01' => 1], [])]),
    'a rate from the next month' => fn (): CollectedTerms => collectedTerms(loans: [new LoanTerms('B', ['2027-01' => 1], [loanRate('9', 0, '2027-02')])]),
    'a plan from the next month' => fn (): CollectedTerms => collectedTerms([samePlan(from: '2027-02')]),
    'a way of paying for other debts' => fn (): CollectedTerms => collectedTerms([new DebtPlan(collectedMonth('2027-01'), PaymentWay::Straight, 100, null, PaymentInterval::Month, collectedMonth('2027-01'), 0)]),
    // Also one that starts after the loans are paid off.
    'a malformed percent' => fn (): CollectedTerms => collectedTerms(loans: [loanA(later: loanRate('1,5', 0, '2050-01'))]),
])->throws(InvalidArgumentException::class);
