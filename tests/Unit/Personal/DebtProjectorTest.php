<?php

declare(strict_types=1);

use App\Costs\LineConverter;
use App\Personal\Debts\DebtForecast;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtOutcome;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\DebtProjector;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\DebtTerms;
use App\Personal\Debts\PaymentWay;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;

function debtMonth(string $month): CarbonImmutable
{
    return CarbonImmutable::parse($month.'-01');
}

function debtRate(string $percent, int $fee = 0, string $from = '2026-12'): DebtRate
{
    return new DebtRate(debtMonth($from), $percent, $fee);
}

function debtPlan(int $amount, PaymentWay $way = PaymentWay::Same, ?string $percent = null, int $purchases = 0, string $from = '2026-12'): DebtPlan
{
    return new DebtPlan(debtMonth($from), $way, $amount, $percent, PaymentInterval::Month, debtMonth($from), $purchases);
}

function quarterlyPlan(string $dueFrom, int $amount = 300000, string $from = '2026-12'): DebtPlan
{
    return new DebtPlan(debtMonth($from), PaymentWay::Same, $amount, null, PaymentInterval::Quarter, debtMonth($dueFrom), 0);
}

/**
 * A loan of 20 000 at 12 % from December 2026 unless said.
 *
 * @param  list<DebtPlan>  $plans
 * @param  list<DebtRate>|null  $rates
 * @param  array<string, int>  $paid
 * @param  array<string, int>  $balances
 */
function loanTerms(array $plans, ?array $rates = null, array $paid = [], array $balances = [], string $currency = 'SEK'): DebtTerms
{
    return new DebtTerms(DebtKind::Loan, $currency, ['2026-12' => 2000000, ...$balances], $rates ?? [debtRate('12')], $plans, $paid, null);
}

/**
 * A card with a bill of 10 000 at 18 % in December 2026.
 *
 * @param  array<string, int>  $paid
 */
function cardTerms(DebtPlan $plan, array $paid = [], ?string $endedFrom = null, int $fee = 0, string $percent = '18', int $bill = 1000000): DebtTerms
{
    return new DebtTerms(DebtKind::Card, 'SEK', ['2026-12' => $bill], [debtRate($percent, $fee)], [$plan], $paid, $endedFrom === null ? null : debtMonth($endedFrom));
}

/**
 * The same debt, moved into another one from a month on.
 */
function movedTerms(DebtTerms $terms, string $from): DebtTerms
{
    return new DebtTerms($terms->kind, $terms->currency, $terms->balances, $terms->rates, $terms->plans, $terms->paid, $terms->endedFrom, debtMonth($from));
}

function projectDebt(DebtTerms $terms, string $now = '2026-12'): DebtForecast
{
    return DebtProjector::project($terms, debtMonth($now));
}

/**
 * The months with something to pay on their due day.
 *
 * @return list<DebtMonth>
 */
function dueDebtMonths(DebtForecast $forecast): array
{
    return array_values(array_filter($forecast->rows(), fn (DebtMonth $row): bool => $row->due && $row->plannedMinor > 0));
}

it('knows the ways of paying of each kind', function (): void {
    $ways = fn (DebtKind $kind): array => array_values(array_filter(PaymentWay::cases(), fn (PaymentWay $way): bool => $way->fits($kind)));

    expect($ways(DebtKind::Card))->toBe([PaymentWay::Same, PaymentWay::Full, PaymentWay::Lowest])
        ->and($ways(DebtKind::Loan))->toBe([PaymentWay::Same, PaymentWay::Straight])
        ->and($ways(DebtKind::Student))->toBe([PaymentWay::Same, PaymentWay::Straight])
        ->and($ways(DebtKind::Instalment))->toBe([PaymentWay::Same, PaymentWay::Straight])
        ->and($ways(DebtKind::Collected))->toBe([PaymentWay::Same, PaymentWay::Minimum])
        ->and(array_column(DebtKind::cases(), 'value'))->toBe(['card', 'student', 'instalment', 'loan', 'collected'])
        ->and(array_column(PaymentWay::cases(), 'value'))->toBe(['same', 'straight', 'full', 'lowest', 'minimum'])
        ->and(DebtKind::Card->isCard())->toBeTrue()
        ->and(DebtKind::Loan->isCard())->toBeFalse();
});

it('projects a debt until it is paid off', function (DebtTerms $terms, int $payments, ?int $interest, int $last): void {
    $forecast = projectDebt($terms);
    $due = dueDebtMonths($forecast);
    $sum = array_sum(array_map(fn (DebtMonth $row): int => $row->interestMinor, $forecast->rows()));

    expect($forecast->outcome)->toBe(DebtOutcome::PaidOff)
        ->and($due)->toHaveCount($payments)
        ->and(array_last($due)?->paidMinor)->toBe($last)
        ->and($forecast->payoffMonth()?->toDateString())->toBe(array_last($due)?->month->toDateString())
        ->and($forecast->settlesAt())->toBeNull();

    if ($interest !== null) {
        expect($sum)->toBe($interest);
    }

    if ($terms->paid === []) {
        expect($forecast->payments())->toBe($payments)
            ->and($forecast->interest())->toBe($sum);
    }
})->with([
    'the same amount' => fn (): array => [loanTerms([debtPlan(100000)]), 23, 242696, 42696],
    'a higher amount' => fn (): array => [loanTerms([debtPlan(150000)]), 15, 157403, 57403],
    'straight with a fee' => fn (): array => [loanTerms([debtPlan(100000, PaymentWay::Straight)], [debtRate('12', 2500)]), 20, 210000, 103500],
    'nothing paid in December' => fn (): array => [loanTerms([debtPlan(100000)], paid: ['2026-12' => 0]), 24, 267840, 67840],
    'more paid in December' => fn (): array => [loanTerms([debtPlan(100000)], paid: ['2026-12' => 300000]), 20, 196858, 96858],
    'quarterly from December' => fn (): array => [loanTerms([quarterlyPlan('2026-12')]), 8, 216641, 116641],
    'quarterly from February' => fn (): array => [loanTerms([quarterlyPlan('2027-02')]), 8, 265839, 165839],
    'quarterly with a new rate' => fn (): array => [loanTerms([quarterlyPlan('2027-02')], [debtRate('12'), debtRate('6', from: '2027-01')]), 8, 134236, 34236],
    'quarterly with a new balance' => fn (): array => [loanTerms([quarterlyPlan('2027-02')], balances: ['2027-01' => 1800000]), 7, 215034, 215034],
    'quarterly with an extra payment' => fn (): array => [loanTerms([quarterlyPlan('2027-02')], paid: ['2027-01' => 200000]), 7, 219811, 219811],
    'a card' => fn (): array => [cardTerms(debtPlan(50000)), 24, 176702, 26702],
    'a card, a higher amount' => fn (): array => [cardTerms(debtPlan(75000)), 15, 105595, 55595],
    'a card, the lowest amount' => fn (): array => [cardTerms(debtPlan(20000, PaymentWay::Lowest, '3')), 72, null, 12228],
    'an instalment with a fee' => fn (): array => [new DebtTerms(DebtKind::Instalment, 'SEK', ['2026-12' => 300000], [debtRate('0', 500)], [debtPlan(50500)], [], null), 6, 0, 50500],
]);

it('never pays off a loan whose payment only covers the interest', function (): void {
    $forecast = projectDebt(loanTerms([debtPlan(20000)]));

    expect($forecast->outcome)->toBe(DebtOutcome::Never)
        ->and($forecast->payoffMonth())->toBeNull()
        ->and($forecast->interest())->toBeNull()
        ->and($forecast->payments())->toBeNull()
        ->and($forecast->settlesAt())->toBeNull()
        ->and($forecast->rows())->toHaveCount(DebtProjector::MAX_MONTHS)
        ->and($forecast->after12())->toBe(['owed' => 2000000, 'interest' => 240000]);
});

it('counts the longest run from the present month', function (): void {
    expect(projectDebt(loanTerms([debtPlan(20000)]), '2027-12')->rows())->toHaveCount(DebtProjector::MAX_MONTHS + 12);
});

it('covers fee and interest before the debt', function (): void {
    $forecast = projectDebt(loanTerms([debtPlan(100000)], [debtRate('12', 2500)], paid: ['2026-12' => 10000]));

    // 100 paid of 200 in interest and 25 in fee: 125 more is owed, which then carries interest.
    expect($forecast->rows()[0])->toEqual(new DebtMonth(debtMonth('2026-12'), 2000000, 20000, 2500, true, 100000, 10000, 2012500))
        ->and($forecast->rows()[1])->toEqual(new DebtMonth(debtMonth('2027-01'), 2012500, 20125, 2500, true, 100000, 100000, 1935125));
});

it('settles or grows a card with purchases', function (DebtTerms $terms, DebtOutcome $outcome, ?int $settlesAt): void {
    $forecast = projectDebt($terms);

    expect($forecast->outcome)->toBe($outcome)
        ->and($forecast->settlesAt())->toBe($settlesAt)
        ->and($forecast->payoffMonth())->toBeNull()
        ->and($forecast->interest())->toBeNull()
        ->and($forecast->payments())->toBeNull();
})->with([
    'the whole bill' => fn (): array => [cardTerms(debtPlan(0, PaymentWay::Full, purchases: 100000)), DebtOutcome::Settles, 100000],
    'more than the purchases' => fn (): array => [cardTerms(debtPlan(150000, purchases: 100000)), DebtOutcome::Settles, 100000],
    'less than the purchases' => fn (): array => [cardTerms(debtPlan(50000, purchases: 100000)), DebtOutcome::Grows, null],
    'the lowest amount' => fn (): array => [cardTerms(debtPlan(20000, PaymentWay::Lowest, '3', 30000)), DebtOutcome::Settles, 1941684],
    'still falling after 100 years' => fn (): array => [cardTerms(debtPlan(50000, purchases: 49999), percent: '0'), DebtOutcome::Settles, null],
    'still growing after 100 years' => fn (): array => [cardTerms(debtPlan(50000, purchases: 50001), percent: '0'), DebtOutcome::Grows, null],
]);

it('puts interest, fee and purchases on the next bill of a card', function (): void {
    $forecast = projectDebt(cardTerms(debtPlan(150000, purchases: 100000), fee: 2500));

    expect($forecast->rows()[0])->toEqual(new DebtMonth(debtMonth('2026-12'), 1000000, 12750, 2500, true, 150000, 150000, 850000))
        ->and($forecast->rows()[1]->owedMinor)->toBe(965250)
        ->and(projectDebt(cardTerms(debtPlan(150000, purchases: 100000)))->rows()[1]->owedMinor)->toBe(962750)
        ->and(projectDebt(cardTerms(debtPlan(50000), ['2026-12' => 300000]))->rows()[1]->owedMinor)->toBe(710500);
});

it('charges neither interest nor fee after a card is paid in full', function (): void {
    $forecast = projectDebt(cardTerms(debtPlan(0, PaymentWay::Full, purchases: 100000), fee: 2500));

    expect($forecast->rows()[0])->toEqual(new DebtMonth(debtMonth('2026-12'), 1000000, 0, 0, true, 1000000, 1000000, 0))
        ->and($forecast->rows()[1]->owedMinor)->toBe(100000);
});

it('rounds the percent of a bill half up', function (): void {
    // 3 % of 100,50 is 3,015.
    expect(projectDebt(cardTerms(debtPlan(0, PaymentWay::Lowest, '3'), bill: 10050))->rows()[0]->plannedMinor)->toBe(302);
});

it('tells what a card comes to in a year', function (int $payment, int $owed, int $interest): void {
    expect(projectDebt(cardTerms(debtPlan($payment, purchases: 30000)))->after12())->toBe(['owed' => $owed, 'interest' => $interest]);
})->with([
    '500' => [50000, 925014, 165014],
    '1 000' => [100000, 263170, 103170],
]);

it('owes nothing in a year when the debt is paid off before', function (): void {
    $forecast = projectDebt(loanTerms([debtPlan(1000000)]));

    expect($forecast->after12())->toBe(['owed' => 0, 'interest' => $forecast->interest()]);
});

it('stops before a growing debt outgrows an integer', function (DebtTerms $terms, DebtOutcome $outcome): void {
    $forecast = projectDebt($terms);
    $rows = $forecast->rows();

    expect($forecast->outcome)->toBe($outcome)
        ->and(count($rows))->toBeLessThan(DebtProjector::MAX_MONTHS)
        ->and(max(array_map(fn (DebtMonth $row): int => $row->owedMinor, $rows)))->toBeLessThanOrEqual(LineConverter::MAX_BASE_MINOR)
        ->and($forecast->payoffMonth())->toBeNull();
})->with([
    'a loan' => fn (): array => [loanTerms([debtPlan(1)], [debtRate('100')]), DebtOutcome::Never],
    'a card' => fn (): array => [cardTerms(debtPlan(1), percent: '100'), DebtOutcome::Never],
    'a card with purchases' => fn (): array => [cardTerms(debtPlan(1, purchases: 1), percent: '100'), DebtOutcome::Grows],
]);

it('counts from the month after when this month is paid', function (): void {
    $paid = ['2026-12' => 100000];
    $forecast = projectDebt(loanTerms([debtPlan(100000)], paid: $paid));

    expect($forecast->nextUnpaid()?->month->format('Y-m'))->toBe('2027-01')
        ->and($forecast->payments())->toBe(22)
        ->and($forecast->interest())->toBe(222696)
        ->and(projectDebt(loanTerms([debtPlan(100000)]))->nextUnpaid()?->month->format('Y-m'))->toBe('2026-12')
        ->and(projectDebt(loanTerms([debtPlan(100000)], paid: [...$paid, '2027-01' => 0]))->nextUnpaid()?->month->format('Y-m'))->toBe('2027-02');
});

it('counts from the first month of a debt that starts later', function (): void {
    expect(projectDebt(loanTerms([debtPlan(100000)]), '2026-10')->nextUnpaid()?->month->format('Y-m'))->toBe('2026-12');
});

it('has nothing left to count for a debt paid off earlier', function (): void {
    $forecast = projectDebt(loanTerms([debtPlan(100000)]), '2030-01');

    expect($forecast->outcome)->toBe(DebtOutcome::PaidOff)
        ->and($forecast->nextUnpaid())->toBeNull()
        ->and($forecast->payments())->toBe(0)
        ->and($forecast->interest())->toBe(0)
        ->and($forecast->after12())->toBe(['owed' => 0, 'interest' => 0])
        ->and($forecast->payoffMonth()?->format('Y-m'))->toBe('2028-10');
});

it('covers the months of a quarter', function (): void {
    $forecast = projectDebt(loanTerms([quarterlyPlan('2027-02')]));
    $covering = fn (string $month): ?string => $forecast->coveringIn(debtMonth($month))?->month->format('Y-m');

    expect($covering('2026-12'))->toBeNull()
        ->and($covering('2027-01'))->toBeNull()
        ->and($covering('2027-02'))->toBe('2027-02')
        ->and($covering('2027-04'))->toBe('2027-02')
        ->and($covering('2027-05'))->toBe('2027-05')
        // The last payment, in November 2028, covers its quarter too, though the debt is gone.
        ->and($covering('2029-01'))->toBe('2028-11')
        ->and($covering('2029-02'))->toBeNull()
        ->and(projectDebt(loanTerms([debtPlan(100000)]))->coveringIn(debtMonth('2028-11')))->toBeNull();
});

it('does not move a quarterly payment when only the rate changes', function (): void {
    $due = fn (DebtTerms $terms): array => array_map(fn (DebtMonth $row): string => $row->month->format('Y-m'), array_slice(dueDebtMonths(projectDebt($terms)), 0, 3));

    expect($due(loanTerms([quarterlyPlan('2027-02')], [debtRate('6', from: '2027-03'), debtRate('12')])))->toBe(['2027-02', '2027-05', '2027-08']);
});

it('keeps unpaid interest over a change of plan', function (): void {
    $forecast = projectDebt(loanTerms([quarterlyPlan('2027-02'), quarterlyPlan('2027-03', from: '2027-01')]));

    expect($forecast->month(debtMonth('2027-02'))?->due)->toBeFalse()
        ->and($forecast->month(debtMonth('2027-03'))?->interestMinor)->toBe(80000);
});

it('goes from monthly to quarterly and back between two due months', function (): void {
    $forecast = projectDebt(loanTerms([debtPlan(100000), quarterlyPlan('2027-03', from: '2027-01'), debtPlan(100000, from: '2027-05')]));
    $rows = array_map(fn (DebtMonth $row): array => [$row->month->format('Y-m'), $row->due, $row->interestMinor, $row->paidMinor, $row->leftMinor], array_slice($forecast->rows(), 0, 7));

    // 1 % a month. January and February wait for March: 3 x 192,00. April waits for May: 2 x 167,76. June: 161,1152.
    expect($rows)->toBe([
        ['2026-12', true, 20000, 100000, 1920000],
        ['2027-01', false, 0, 0, 1920000],
        ['2027-02', false, 0, 0, 1920000],
        ['2027-03', true, 57600, 300000, 1677600],
        ['2027-04', false, 0, 0, 1677600],
        ['2027-05', true, 33552, 100000, 1611152],
        ['2027-06', true, 16112, 100000, 1527264],
    ]);
});

it('adds what a payment below the interest of a quarter does not cover', function (): void {
    $forecast = projectDebt(loanTerms([quarterlyPlan('2027-02')], [debtRate('12', 2500)], paid: ['2027-02' => 10000]));

    // 3 x 200,00 and 25,00 less 100,00 is 525,00 more. The next quarter is 3 x 205,25 on 20 525,00, and 25,00.
    expect($forecast->month(debtMonth('2027-02')))->toEqual(new DebtMonth(debtMonth('2027-02'), 2000000, 60000, 2500, true, 300000, 10000, 2052500))
        ->and($forecast->month(debtMonth('2027-05')))->toEqual(new DebtMonth(debtMonth('2027-05'), 2052500, 61575, 2500, true, 300000, 300000, 1816575));
});

it('works out unpaid interest again on a new balance', function (): void {
    expect(projectDebt(loanTerms([quarterlyPlan('2027-02')], balances: ['2027-01' => 1800000]))->month(debtMonth('2027-02'))?->interestMinor)->toBe(54000);
});

it('takes the unpaid interest at the next due month when an extra payment clears the debt', function (): void {
    $forecast = projectDebt(loanTerms([quarterlyPlan('2027-02')], [debtRate('12', 2500)], paid: ['2027-01' => 9000000]));

    expect($forecast->rows())->toHaveCount(3)
        ->and($forecast->rows()[1])->toEqual(new DebtMonth(debtMonth('2027-01'), 2000000, 0, 0, false, 0, 2000000, 0))
        ->and($forecast->rows()[2])->toEqual(new DebtMonth(debtMonth('2027-02'), 0, 40000, 2500, true, 42500, 42500, 0))
        ->and($forecast->outcome)->toBe(DebtOutcome::PaidOff)
        ->and($forecast->payoffMonth()?->format('Y-m'))->toBe('2027-02');
});

it('goes on to a balance entered after the debt was paid off', function (): void {
    $forecast = projectDebt(loanTerms([debtPlan(2100000)], [debtRate('12', 2500)], balances: ['2027-03' => 100000]));

    expect($forecast->rows())->toHaveCount(4)
        ->and($forecast->month(debtMonth('2027-01')))->toEqual(new DebtMonth(debtMonth('2027-01'), 0, 0, 0, false, 0, 0, 0))
        ->and($forecast->month(debtMonth('2027-03'))?->paidMinor)->toBe(103500)
        ->and($forecast->payoffMonth()?->format('Y-m'))->toBe('2027-03');
});

it('is paid off in the month of a balance of nothing', function (): void {
    $forecast = projectDebt(loanTerms([debtPlan(100000)], balances: ['2027-02' => 0]));

    expect($forecast->outcome)->toBe(DebtOutcome::PaidOff)
        ->and($forecast->payoffMonth()?->format('Y-m'))->toBe('2027-02')
        ->and($forecast->payments())->toBe(2);
});

it('ends a card from its month', function (): void {
    $forecast = projectDebt(cardTerms(debtPlan(0, PaymentWay::Full, purchases: 100000), endedFrom: '2027-02'));

    expect($forecast->rows())->toHaveCount(2)
        ->and($forecast->month(debtMonth('2027-01'))?->owedMinor)->toBe(100000)
        ->and($forecast->month(debtMonth('2027-02')))->toBeNull()
        ->and($forecast->outcome)->toBe(DebtOutcome::PaidOff)
        ->and($forecast->after12()['owed'])->toBe(0);
});

it('never pays off a card that ended with something owed', function (string $endedFrom, int $rows, int $owed): void {
    $forecast = projectDebt(cardTerms(debtPlan(50000), endedFrom: $endedFrom));

    expect($forecast->outcome)->toBe(DebtOutcome::Never)
        ->and($forecast->rows())->toHaveCount($rows)
        ->and($forecast->payoffMonth())->toBeNull()
        ->and($forecast->interest())->toBeNull()
        ->and($forecast->after12()['owed'])->toBe($owed);
})->with([
    'before its first bill' => ['2026-11', 0, 1000000],
    'in the month of its first bill' => ['2026-12', 0, 1000000],
    'a month later' => ['2027-01', 1, 950000],
]);

it('is paid off when a card ended before a first bill of nothing', function (): void {
    expect(projectDebt(cardTerms(debtPlan(50000), endedFrom: '2026-12', bill: 0))->outcome)->toBe(DebtOutcome::PaidOff);
});

it('has a month of nothing for a card that is paid off', function (): void {
    expect(projectDebt(cardTerms(debtPlan(1000000)))->month(debtMonth('2027-05')))->toEqual(new DebtMonth(debtMonth('2027-05'), 0, 0, 0, true, 0, 0, 0));
});

it('ends a debt before the month it moves', function (DebtTerms $terms): void {
    $forecast = projectDebt(movedTerms($terms, '2027-03'));

    // Until then it is as it would have been.
    expect($forecast->rows())->toEqual(array_slice(projectDebt($terms)->rows(), 0, 3))
        ->and($forecast->rows())->toHaveCount(3)
        ->and($forecast->outcome)->toBe(DebtOutcome::Moved)
        ->and($forecast->month(debtMonth('2027-03')))->toBeNull()
        ->and($forecast->payoffMonth())->toBeNull()
        ->and($forecast->interest())->toBeNull()
        ->and($forecast->payments())->toBeNull()
        ->and($forecast->settlesAt())->toBeNull()
        // It is the other debt that owes it.
        ->and($forecast->after12()['owed'])->toBe(0);
})->with([
    'a loan' => fn (): DebtTerms => loanTerms([debtPlan(100000)]),
    'a quarterly loan' => fn (): DebtTerms => loanTerms([quarterlyPlan('2027-02')]),
    'a card' => fn (): DebtTerms => cardTerms(debtPlan(50000)),
    'a card with purchases' => fn (): DebtTerms => cardTerms(debtPlan(150000, purchases: 100000)),
    'a card that owes nothing' => fn (): DebtTerms => cardTerms(debtPlan(1000000)),
]);

it('has no months of a debt that moves in its first one', function (): void {
    $forecast = projectDebt(movedTerms(loanTerms([debtPlan(100000)]), '2026-12'));

    expect($forecast->rows())->toBe([])
        ->and($forecast->outcome)->toBe(DebtOutcome::Moved);
});

it('is paid off when that comes before the move', function (): void {
    expect(projectDebt(movedTerms(loanTerms([debtPlan(9000000)]), '2027-03'))->outcome)->toBe(DebtOutcome::PaidOff);
});

it('keeps the month a debt moves when its plan is replaced', function (): void {
    $terms = new DebtTerms(DebtKind::Loan, 'SEK', ['2026-12' => 2000000], [debtRate('12')], [debtPlan(100000)], [], null, CarbonImmutable::parse('2027-03-17'));

    expect($terms->withPlan(debtPlan(50000), dropLater: true)->movedFrom?->toDateString())->toBe('2027-03-01');
});

it('refuses the minimum of collected loans for a debt of its own', function (): void {
    projectDebt(loanTerms([debtPlan(0, PaymentWay::Minimum)]));
})->throws(InvalidArgumentException::class);

it('takes any day of a month as that month', function (): void {
    $forecast = DebtProjector::project(loanTerms([debtPlan(100000)]), CarbonImmutable::parse('2027-01-31 23:00'));

    expect($forecast->nextUnpaid()?->month->toDateString())->toBe('2027-01-01')
        ->and($forecast->month(CarbonImmutable::parse('2027-01-31 23:00'))?->owedMinor)->toBe(1920000);
});

it('replaces a plan from the same month and later ones when asked', function (): void {
    $terms = loanTerms([$first = debtPlan(1), debtPlan(2, from: '2027-01'), $later = debtPlan(3, from: '2027-02')]);
    $new = debtPlan(4, from: '2027-01');

    expect($terms->withPlan($new, false)->plans)->toEqualCanonicalizing([$first, $later, $new])
        ->and($terms->withPlan($new, true)->plans)->toEqualCanonicalizing([$first, $new])
        ->and($terms->plans)->toHaveCount(3);
});

it('finds the lowest payment that ends the debt', function (): void {
    $lowest = fn (DebtTerms $terms): ?int => DebtProjector::lowestPayment($terms, debtMonth('2026-12'));

    expect($lowest(loanTerms([debtPlan(20000)])))->toBe(20100)
        // A currency without a smaller unit is searched in its own whole units.
        ->and($lowest(loanTerms([debtPlan(20000)], currency: 'JPY')))->toBe(20001)
        ->and($lowest(cardTerms(debtPlan(20000, purchases: 30000))))->toBeNull()
        ->and($lowest(loanTerms([debtPlan(100000)], balances: ['2026-12' => 0])))->toBeNull();
});

it('finds a lowest payment that is exact', function (DebtTerms $terms): void {
    $now = debtMonth('2026-12');
    $lowest = DebtProjector::lowestPayment($terms, $now) ?? 0;
    $plan = $terms->plans[0];
    $outcome = fn (int $amount): DebtOutcome => DebtProjector::project($terms->withPlan(new DebtPlan($plan->from, PaymentWay::Same, $amount, null, $plan->interval, $plan->dueFrom, 0), true), $now)->outcome;

    expect($lowest)->toBeGreaterThan(0)
        ->and($outcome($lowest))->toBe(DebtOutcome::PaidOff)
        ->and($outcome($lowest - 100))->toBe(DebtOutcome::Never);
})->with([
    'quarterly' => fn (): DebtTerms => loanTerms([quarterlyPlan('2027-02', 100)]),
    'with a fee and a later rate' => fn (): DebtTerms => loanTerms([debtPlan(100)], [debtRate('3', 2500), debtRate('15.25', 5000, '2028-01')]),
    'a card' => fn (): DebtTerms => cardTerms(debtPlan(100), fee: 1900),
    'without interest' => fn (): DebtTerms => loanTerms([debtPlan(0)], [debtRate('0')]),
    'the largest debt' => fn (): DebtTerms => loanTerms([debtPlan(1)], [debtRate('100')], balances: ['2026-12' => LineConverter::MAX_BASE_MINOR]),
]);

it('keeps the due months when it looks for the lowest payment of a debt already running', function (): void {
    // Paid 0 in February, so the search starts in March: 20 600 is owed, with the next payment in May.
    $terms = loanTerms([quarterlyPlan('2027-02', 100)], paid: ['2027-02' => 0]);
    $lowest = DebtProjector::lowestPayment($terms, debtMonth('2027-02'));

    // A quarter's interest on 20 600 is 618.
    expect($lowest)->toBe(61900);
});

it('refuses a debt without a balance', function (): void {
    projectDebt(new DebtTerms(DebtKind::Loan, 'SEK', [], [debtRate('12')], [debtPlan(100000)], [], null));
})->throws(InvalidArgumentException::class);

it('refuses a balance without a rate or a plan in force', function (DebtTerms $terms): void {
    projectDebt($terms);
})->with([
    'no rate' => fn (): DebtTerms => loanTerms([debtPlan(100000)], []),
    'a rate from the next month' => fn (): DebtTerms => loanTerms([debtPlan(100000)], [debtRate('12', from: '2027-01')]),
    'no plan' => fn (): DebtTerms => loanTerms([]),
    'a plan from the next month' => fn (): DebtTerms => loanTerms([debtPlan(100000, from: '2027-01')]),
])->throws(InvalidArgumentException::class);

it('refuses a malformed percent without repeating it', function (string $percent): void {
    $refused = fn (DebtTerms $terms): Closure => fn (): DebtForecast => projectDebt($terms);
    $silent = function (InvalidArgumentException $exception): void {
        expect($exception->getMessage())->toBe('A percent is a decimal number with at most four decimals.');
    };

    expect($refused(loanTerms([debtPlan(100000)], [debtRate($percent)])))->toThrow($silent)
        // Also one that starts after the debt is paid off.
        ->and($refused(loanTerms([debtPlan(9000000)], [debtRate('12'), debtRate($percent, from: '2030-01')])))->toThrow($silent)
        ->and($refused(cardTerms(debtPlan(20000, PaymentWay::Lowest, $percent))))->toThrow($silent);
})->with(['', 'abc', '1e1', '-1', '+1', ' 1', "1\n", '1,5', '.5', '1.', '1.23456']);

it('refuses the lowest amount of a bill without a percent', function (): void {
    projectDebt(cardTerms(debtPlan(20000, PaymentWay::Lowest)));
})->throws(InvalidArgumentException::class);
