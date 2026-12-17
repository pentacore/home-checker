<?php

declare(strict_types=1);

use App\Costs\LineShare;
use App\Costs\SplitCalculator;
use App\Costs\SplitRule;
use App\Money\Money;

function sek(int $minor): Money
{
    return Money::of($minor, 'SEK');
}

/**
 * A line of a month with no savings, split by income share at the given partner ratio.
 */
function lineOf(int $base, string $ratio = '0.5000000000'): LineShare
{
    return SplitCalculator::lineShare(sek($base), sek(0), SplitRule::IncomeShare, $ratio);
}

it('keeps a transfer that is already a multiple of 100 kr', function (): void {
    $shares = [lineOf(500000), lineOf(1120000)];

    $totals = SplitCalculator::monthTotals($shares, sek(1620000), sek(0), sek(10000), null, null);

    expect($totals->partnerParts->minor)->toBe(810000)
        ->and($totals->calculatedTransfer->minor)->toBe(810000)
        ->and($totals->transfer->minor)->toBe(810000)
        ->and($totals->payerRemainder->minor)->toBe(810000);
});

it('rounds up one minor unit past a multiple', function (): void {
    // 1 620 002 halves to 810 001, one öre past 8 100 kr.
    $totals = SplitCalculator::monthTotals([lineOf(1620002)], sek(1620002), sek(0), sek(10000), null, null);

    expect($totals->partnerParts->minor)->toBe(810001)
        ->and($totals->calculatedTransfer->minor)->toBe(820000)
        ->and($totals->transfer->minor)->toBe(820000)
        ->and($totals->payerRemainder->minor)->toBe(1620002 - 820000);
});

it('always splits a line into parts that add up to the shared amount', function (int $base, string $ratio): void {
    $share = lineOf($base, $ratio);

    expect($share->shared->minor)->toBe($base)
        ->and($share->partnerPart->plus($share->payerPart)->equals($share->shared))->toBeTrue()
        ->and($share->partnerPart->minor)->toBeGreaterThanOrEqual(0)
        ->and($share->payerPart->minor)->toBeGreaterThanOrEqual(0)
        ->and($share->partnerRatio)->toBe($ratio);
})->with(function (): Generator {
    foreach ([0, 1, 99, 33333, 100001, 1999999] as $base) {
        foreach (['0', '0.0000000001', '0.3559322034', '0.5000000000', '0.6440677966', '1.0000000000'] as $ratio) {
            yield "{$base} at {$ratio}" => [$base, $ratio];
        }
    }
});

it('rounds the partner part of a line half up to the öre', function (): void {
    // 1 öre at one half is 0.5, which rounds up to 1: the partner takes it, the payer none.
    $share = lineOf(1);

    expect($share->partnerPart->minor)->toBe(1)
        ->and($share->payerPart->minor)->toBe(0);
});

it('splits on the amount after savings', function (): void {
    // The first loan month: 19 086 kr cost, 4 000 kr of it from savings.
    $share = SplitCalculator::lineShare(sek(1908600), sek(400000), SplitRule::IncomeShare, '0.3559322034');

    expect($share->shared->minor)->toBe(1508600)
        ->and($share->partnerPart->minor)->toBe(536959)
        ->and($share->payerPart->minor)->toBe(1508600 - 536959);

    $totals = SplitCalculator::monthTotals([$share], sek(1908600), sek(400000), sek(10000), null, null);

    expect($totals->total->minor)->toBe(1908600)
        ->and($totals->fromSavings->minor)->toBe(400000)
        ->and($totals->shared->minor)->toBe(1508600)
        ->and($totals->calculatedTransfer->minor)->toBe(540000)
        ->and($totals->payerRemainder->minor)->toBe(1508600 - 540000);
});

it('uses the override and keeps the calculated transfer', function (): void {
    $shares = [lineOf(500000), lineOf(1120000)];

    $totals = SplitCalculator::monthTotals($shares, sek(1620000), sek(0), sek(10000), sek(760000), 'The sheet hardcoded 36 %.');

    expect($totals->calculatedTransfer->minor)->toBe(810000)
        ->and($totals->transfer->minor)->toBe(760000)
        ->and($totals->override?->minor)->toBe(760000)
        ->and($totals->overrideReason)->toBe('The sheet hardcoded 36 %.')
        ->and($totals->partnerParts->minor)->toBe(810000)
        ->and($totals->payerRemainder->minor)->toBe(1620000 - 760000);
});

it('has no override and no reason without one', function (): void {
    $totals = SplitCalculator::monthTotals([lineOf(100)], sek(100), sek(0), sek(10000), null, 'ignored without an override');

    expect($totals->override)->toBeNull()
        ->and($totals->overrideReason)->toBeNull();
});

it('rejects savings above the cost', function (): void {
    SplitCalculator::lineShare(sek(100000), sek(100001), SplitRule::IncomeShare, '0.5');
})->throws(InvalidArgumentException::class);

it('rejects a ratio outside zero to one', function (string $ratio): void {
    SplitCalculator::lineShare(sek(100000), sek(0), SplitRule::IncomeShare, $ratio);
})->with(['1.0000000001', '2', '-0.1'])->throws(InvalidArgumentException::class);

it('rejects line shares that do not add up to the month', function (): void {
    SplitCalculator::monthTotals([lineOf(1000)], sek(1001), sek(0), sek(10000), null, null);
})->throws(InvalidArgumentException::class);

it('gives a zero transfer for a zero month', function (): void {
    $totals = SplitCalculator::monthTotals([], sek(0), sek(0), sek(10000), null, null);

    expect($totals->total->minor)->toBe(0)
        ->and($totals->shared->minor)->toBe(0)
        ->and($totals->partnerParts->minor)->toBe(0)
        ->and($totals->calculatedTransfer->minor)->toBe(0)
        ->and($totals->transfer->minor)->toBe(0)
        ->and($totals->payerRemainder->minor)->toBe(0);
});
