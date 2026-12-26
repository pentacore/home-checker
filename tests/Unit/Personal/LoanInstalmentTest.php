<?php

declare(strict_types=1);

use App\Costs\LineConverter;
use App\Personal\Debts\CollectedProjector;
use App\Personal\Debts\CollectedTerms;
use App\Personal\Debts\DebtOutcome;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\LoanInstalment;
use App\Personal\Debts\LoanRate;
use App\Personal\Debts\LoanTerms;
use App\Personal\Debts\PaymentWay;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;

it('works out the same amount for every month, and what is left', function (int $original, string $percent, int $months, int $paid, int $monthly, int $left): void {
    $instalment = LoanInstalment::of($original, $percent, $months, $paid);

    expect([$instalment->monthlyMinor, $instalment->leftMinor])->toBe([$monthly, $left]);
})->with([
    'no payment made' => [1000000, '12', 24, 0, 47073, 1000000],
    'one payment made' => [1000000, '12', 24, 1, 47073, 962927],
    'six payments made' => [1000000, '12', 24, 6, 47073, 771927],
    'all but one made' => [1000000, '12', 24, 23, 47073, 46620],
    'all made, though rounding leaves some öre' => [1000000, '12', 24, 24, 47073, 0],
    'no interest' => [1000000, '0', 24, 0, 41667, 1000000],
    'no interest, six payments made' => [1000000, '0', 24, 6, 41667, 749998],
    'no interest, half an öre is rounded up' => [100, '0', 8, 7, 13, 9],
    'one month' => [1000000, '12', 1, 0, 1010000, 1000000],
    'one month, paid' => [1000000, '12', 1, 1, 1010000, 0],
    'the highest interest and the longest time' => [1000000, '100', 600, 0, 83333, 1000000],
    'the largest amount' => [LineConverter::MAX_BASE_MINOR, '12', 24, 6, 47073472223, 771923440554],
    'the largest amount, the highest interest and the longest time' => [LineConverter::MAX_BASE_MINOR, '100', 600, 0, 83333333333, LineConverter::MAX_BASE_MINOR],
    'the largest payment' => [LineConverter::MAX_BASE_MINOR, '100', 1, 0, 1083333333333, LineConverter::MAX_BASE_MINOR],
    'four decimals' => [1000000, '6.2575', 36, 12, 30539, 687239],
    'the lowest interest' => [1000000, '0.0001', 24, 0, 41667, 1000000],
    'never less than one öre' => [1, '0', 600, 0, 1, 1],
    'never below zero' => [1, '0', 600, 300, 1, 0],
]);

it('pays the loan off in the time given', function (int $original, string $percent, int $months): void {
    $first = CarbonImmutable::parse('2027-01-01');
    $monthly = LoanInstalment::of($original, $percent, $months)->monthlyMinor;
    $forecast = CollectedProjector::project(new CollectedTerms(
        'SEK',
        [new LoanTerms('A', ['2027-01' => $original], [new LoanRate($first, $percent, $monthly)])],
        [new DebtPlan($first, PaymentWay::Minimum, 0, null, PaymentInterval::Month, $first, 0)],
        [],
    ), $first)->whole;

    // Rounding can leave some öre for one more month, at most half an öre and its interest for each payment.
    expect($forecast->outcome)->toBe(DebtOutcome::PaidOff)
        ->and(count($forecast->rows()))->toBeIn([$months, $months + 1])
        ->and($forecast->month($first->addMonths($months))->owedMinor ?? 0)->toBeLessThanOrEqual($months)
        // And what is left on the way is what the projection of the loan says.
        ->and(LoanInstalment::of($original, $percent, $months, $months - 1)->leftMinor)->toBe($forecast->month($first->addMonths($months - 1))?->owedMinor);
})->with([
    [1000000, '12', 24],
    [1000000, '0', 24],
    [1000000, '12', 1],
    [4000000, '14', 60],
    [1500000, '9', 48],
    [1000000, '6.2575', 36],
    [20000000, '4.35', 120],
]);

it('refuses what is no loan, without telling the amount', function (int $original, string $percent, int $months, int $paid): void {
    expect(fn (): LoanInstalment => LoanInstalment::of($original, $percent, $months, $paid))->toThrow(function (InvalidArgumentException $e): void {
        expect($e->getMessage())->not->toContain('7654321');
    });
})->with([
    'nothing borrowed' => [0, '12', 24, 0],
    'less than nothing borrowed' => [-7654321, '12', 24, 0],
    'no month' => [7654321, '12', 0, 0],
    'too many months' => [7654321, '12', 601, 0],
    'less than no payment made' => [7654321, '12', 24, -1],
    'more payments made than there are' => [7654321, '12', 24, 25],
    'a percent that is none' => [7654321, '-1', 24, 0],
]);
