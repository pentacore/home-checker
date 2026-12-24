<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\LineSplit;
use App\Costs\MonthSplit;
use App\Costs\MonthSplitter;
use App\Costs\Participant;
use App\Costs\SplitCalculator;
use App\Costs\SplitRule;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Random\Engine\Mt19937;
use Random\Randomizer;

const SPLIT_PAYER = 1;

function splitSek(int $minor): Money
{
    return Money::of($minor, 'SEK');
}

/**
 * A person on a share of the costs.
 */
function onShare(int $userId, ?int $override = null): Participant
{
    return new Participant($userId, ContributionKind::Share, null, $override === null ? null : splitSek($override));
}

/**
 * A person who pays a fixed amount.
 */
function onFixed(int $userId, int $fixed, ?int $override = null): Participant
{
    return new Participant($userId, ContributionKind::Fixed, splitSek($fixed), $override === null ? null : splitSek($override));
}

/**
 * A month without savings, one line per base amount, split equally between the payer and the sharers.
 *
 * @param  list<int>  $bases
 * @param  list<int>  $sharerIds  The non-payers on a share.
 * @param  list<Participant>  $participants
 */
function splitMonth(array $bases, array $sharerIds, array $participants, int $rounding = 1): MonthSplit
{
    $ratios = MonthSplitter::equalRatios([SPLIT_PAYER, ...$sharerIds], SPLIT_PAYER);
    $lines = array_map(fn (int $base): LineSplit => MonthSplitter::line(splitSek($base), splitSek(0), $ratios), $bases);

    return MonthSplitter::month($lines, splitSek(array_sum($bases)), splitSek(0), splitSek($rounding), $participants);
}

/**
 * The effective transfers in öre, keyed by user id.
 *
 * @return array<int, int>
 */
function effectiveTransfers(MonthSplit $split): array
{
    $transfers = [];

    foreach ($split->transfers as $transfer) {
        $transfers[$transfer->userId] = $transfer->effective->minor;
    }

    return $transfers;
}

it('gives two people exactly what SplitCalculator gives', function (int $seed): void {
    $random = new Randomizer(new Mt19937($seed));
    $partner = 2;
    $incomeShare = '0.'.str_pad((string) $random->getInt(0, 9_999_999_999), 10, '0', STR_PAD_LEFT);
    $equalShares = MonthSplitter::equalRatios([SPLIT_PAYER, $partner], SPLIT_PAYER);

    $oldShares = [];
    $lines = [];
    $total = splitSek(0);
    $fromSavings = splitSek(0);

    foreach (range(1, $random->getInt(1, 30)) as $ignored) {
        $base = splitSek($random->getInt(0, 3_000_000));
        $savings = splitSek($random->getInt(0, 3) === 0 ? $random->getInt(0, $base->minor) : 0);
        $rule = $random->getInt(0, 1) === 0 ? SplitRule::Equal : SplitRule::IncomeShare;

        $oldShares[] = SplitCalculator::lineShare($base, $savings, $rule, $rule->partnerRatio([$partner => $incomeShare], $partner));
        $lines[] = MonthSplitter::line($base, $savings, $rule === SplitRule::Equal ? $equalShares : [$partner => $incomeShare]);
        $total = $total->plus($base);
        $fromSavings = $fromSavings->plus($savings);
    }

    $rounding = splitSek([1, 1000, 10000][$random->getInt(0, 2)]);
    $override = $random->getInt(0, 1) === 0 ? splitSek($random->getInt(0, $total->minus($fromSavings)->minor)) : null;

    $old = SplitCalculator::monthTotals($oldShares, $total, $fromSavings, $rounding, $override, 'Paid by hand.');
    $new = MonthSplitter::month(
        $lines,
        $total,
        $fromSavings,
        $rounding,
        [new Participant($partner, ContributionKind::Share, null, $override, 'Paid by hand.')],
    );

    foreach ($oldShares as $index => $share) {
        expect($lines[$index]->shared->minor)->toBe($share->shared->minor)
            ->and($lines[$index]->parts[$partner]->minor)->toBe($share->partnerPart->minor)
            ->and($lines[$index]->payerPart->minor)->toBe($share->payerPart->minor)
            ->and($lines[$index]->ratios[$partner])->toBe($share->partnerRatio);
    }

    $transfer = $new->transfers[0];

    expect($new->transfers)->toHaveCount(1)
        ->and($new->total->minor)->toBe($old->total->minor)
        ->and($new->fromSavings->minor)->toBe($old->fromSavings->minor)
        ->and($new->shared->minor)->toBe($old->shared->minor)
        ->and($new->fixedTotal->minor)->toBe(0)
        ->and($transfer->parts->minor)->toBe($old->partnerParts->minor)
        ->and($transfer->reduction->minor)->toBe(0)
        ->and($transfer->calculated->minor)->toBe($old->calculatedTransfer->minor)
        ->and($transfer->effective->minor)->toBe($old->transfer->minor)
        ->and($transfer->override?->minor)->toBe($old->override?->minor)
        ->and($transfer->overrideReason)->toBe($old->overrideReason)
        ->and($new->payerRemainder->minor)->toBe($old->payerRemainder->minor);
})->with(range(1, 200));

it('lowers the costs of every sharer by the fixed contributions', function (): void {
    $line = MonthSplitter::line(splitSek(1800000), splitSek(0), [2 => '0.3888888889']);

    $split = MonthSplitter::month([$line], splitSek(1800000), splitSek(0), splitSek(1), [onShare(2), onFixed(3, 180000)]);
    [$partner, $child] = $split->transfers;

    expect($partner->parts->minor)->toBe(700000)
        ->and($partner->reduction->minor)->toBe(70000)
        ->and($partner->calculated->minor)->toBe(630000)
        ->and($child->parts->minor)->toBe(0)
        ->and($child->reduction->minor)->toBe(0)
        ->and($child->effective->minor)->toBe(180000)
        ->and($split->fixedTotal->minor)->toBe(180000)
        ->and($split->payerRemainder->minor)->toBe(990000);
});

it('rounds the reduction half up to the öre', function (): void {
    // The sharer has 50 of the 100 öre, so a fixed öre lowers their cost by 1 x 50 / 100: half an öre.
    $split = splitMonth([100], [2], [onShare(2), onFixed(3, 1)]);

    expect($split->transfers[0]->reduction->minor)->toBe(1)
        ->and($split->transfers[0]->calculated->minor)->toBe(49);
});

it('needs no ratio for a person living alone', function (): void {
    $line = MonthSplitter::line(splitSek(123457), splitSek(0), []);
    $split = MonthSplitter::month([$line], splitSek(123457), splitSek(0), splitSek(10000), []);

    expect($line->payerPart->minor)->toBe(123457)
        ->and($line->parts)->toBe([])
        ->and($split->transfers)->toBe([])
        ->and($split->payerRemainder->minor)->toBe(123457);
});

it('splits equally between three and five', function (): void {
    expect(MonthSplitter::equalRatios([1, 2, 3], 1))->toBe([2 => '0.3333333333', 3 => '0.3333333333'])
        ->and(MonthSplitter::equalRatios([1, 2, 3, 4, 5], 3))
        ->toBe([1 => '0.2000000000', 2 => '0.2000000000', 4 => '0.2000000000', 5 => '0.2000000000'])
        ->and(MonthSplitter::equalRatios([1, 2, 3, 4, 5, 6], 1)[2])->toBe('0.1666666667')
        ->and(MonthSplitter::equalRatios([1], 1))->toBe([]);
});

it('does not round a fixed amount to the step', function (): void {
    $split = splitMonth([500000], [], [onFixed(2, 150050)], 10000);

    expect($split->transfers[0]->calculated->minor)->toBe(150050)
        ->and($split->transfers[0]->effective->minor)->toBe(150050);
});

it('shows a surplus when transfers exceed the shared total', function (): void {
    $split = splitMonth([100000], [2], [onShare(2), onFixed(3, 150000)]);

    expect($split->fixedTotal->minor)->toBe(150000)
        ->and($split->transfers[0]->reduction->minor)->toBe(50000)
        ->and($split->transfers[0]->calculated->minor)->toBe(0)
        ->and($split->payerRemainder->minor)->toBe(-50000);
});

it('keeps an override to the person it belongs to', function (): void {
    $plain = splitMonth([900000], [2, 3], [onShare(2), onShare(3), onFixed(4, 90000)]);
    $overridden = splitMonth([900000], [2, 3], [onShare(2), onShare(3), onFixed(4, 90000, 10000)]);
    $shareOverridden = splitMonth([900000], [2, 3], [onShare(2, 1), onShare(3), onFixed(4, 90000)]);

    expect(effectiveTransfers($overridden))->toBe(array_replace(effectiveTransfers($plain), [4 => 10000]))
        ->and($overridden->payerRemainder->minor)->toBe($plain->payerRemainder->minor + 80000)
        ->and($overridden->fixedTotal->minor)->toBe(90000)
        ->and($overridden->transfers[2]->calculated->minor)->toBe(90000)
        ->and($shareOverridden->transfers[0]->calculated->minor)->toBe($plain->transfers[0]->calculated->minor)
        ->and($shareOverridden->transfers[1]->effective->minor)->toBe($plain->transfers[1]->effective->minor)
        ->and($shareOverridden->transfers[2]->effective->minor)->toBe(90000);
});

it('keeps the calculated transfer a closed month stored', function (): void {
    $receivedAt = CarbonImmutable::parse('2026-11-28');
    $split = splitMonth([100000], [2], [
        new Participant(2, ContributionKind::Share, null, receivedAt: $receivedAt, frozen: splitSek(12345)),
    ]);

    expect($split->transfers[0]->calculated->minor)->toBe(12345)
        ->and($split->transfers[0]->effective->minor)->toBe(12345)
        ->and($split->transfers[0]->receivedAt)->toBe($receivedAt)
        ->and($split->payerRemainder->minor)->toBe(100000 - 12345);
});

it('lists the transfers in user id order', function (): void {
    $split = splitMonth([100000], [5, 2], [onShare(5), onFixed(3, 100), onShare(2)]);

    expect(array_keys(effectiveTransfers($split)))->toBe([2, 3, 5]);
});

it('asks nothing of a person who does not contribute', function (): void {
    $split = splitMonth([100000], [], [new Participant(2, ContributionKind::None, null)], 10000);

    expect($split->transfers[0]->effective->minor)->toBe(0)
        ->and($split->payerRemainder->minor)->toBe(100000);
});

it('always adds up to the shared total', function (int $people, int $base, bool $withFixed): void {
    $sharerIds = $people === 1 ? [] : range(2, $people);
    $participants = array_map(fn (int $id): Participant => onShare($id), $sharerIds);

    if ($withFixed) {
        $participants[] = onFixed($people + 1, 33);
    }

    $line = MonthSplitter::line(splitSek($base), splitSek(0), MonthSplitter::equalRatios([SPLIT_PAYER, ...$sharerIds], SPLIT_PAYER));
    $split = splitMonth([$base, $base, $base], $sharerIds, $participants);

    $parts = array_sum(array_map(fn (Money $part): int => $part->minor, $line->parts));

    expect($parts + $line->payerPart->minor)->toBe($base)
        ->and(array_sum(effectiveTransfers($split)) + $split->payerRemainder->minor)->toBe($base * 3);
})->with([1, 2, 3, 5])->with([0, 1, 3, 100001, 1999999])->with([false, true]);

it('rejects savings outside the cost and a ratio outside zero to one', function (int $fromSavings, string $ratio): void {
    MonthSplitter::line(splitSek(100000), splitSek($fromSavings), [2 => $ratio]);
})->with([
    'savings above the cost' => [100001, '0.5'],
    'savings below zero' => [-1, '0.5'],
    'ratio above one' => [0, '1.0000000001'],
    'negative ratio' => [0, '-0.1'],
])->throws(InvalidArgumentException::class);

it('rejects lines that do not add up to the month', function (): void {
    $line = MonthSplitter::line(splitSek(1000), splitSek(0), []);

    MonthSplitter::month([$line], splitSek(1001), splitSek(0), splitSek(1), []);
})->throws(InvalidArgumentException::class, 'The lines do not share what the month shares.');

it('rejects a fixed contribution without an amount', function (): void {
    splitMonth([1000], [], [new Participant(2, ContributionKind::Fixed, null)]);
})->throws(InvalidArgumentException::class);

it('rejects a part for someone who is not on a share', function (array $participants): void {
    splitMonth([1000], [2], $participants);
})->with([
    'missing from the month' => fn (): array => [],
    'on a fixed amount' => fn (): array => [onFixed(2, 100)],
    'not contributing' => fn (): array => [new Participant(2, ContributionKind::None, null)],
])->throws(InvalidArgumentException::class, 'A line has a part for someone who is not on a share.');

it('rejects a negative fixed amount', function (): void {
    splitMonth([1000], [], [onFixed(2, -1)]);
})->throws(InvalidArgumentException::class, 'A fixed contribution cannot be below zero.');

it('rejects ratios that add up to more than one', function (): void {
    MonthSplitter::line(splitSek(100000), splitSek(0), [2 => '0.5000000000', 3 => '0.5000000001']);
})->throws(InvalidArgumentException::class, 'The ratios add up to more than 1.');

it('lowers unequal parts in proportion to each', function (): void {
    $line = MonthSplitter::line(splitSek(900000), splitSek(0), [2 => '0.4500000000', 3 => '0.2500000000']);

    $split = MonthSplitter::month([$line], splitSek(900000), splitSek(0), splitSek(10000), [onShare(2), onShare(3), onFixed(4, 70000)]);
    [$first, $second] = $split->transfers;

    // Parts 405000 and 225000; 70000 x 0.45 = 31500 and 70000 x 0.25 = 17500 come off before rounding up.
    expect($first->parts->minor)->toBe(405000)
        ->and($second->parts->minor)->toBe(225000)
        ->and($first->reduction->minor)->toBe(31500)
        ->and($second->reduction->minor)->toBe(17500)
        ->and(effectiveTransfers($split))->toBe([2 => 380000, 3 => 210000, 4 => 70000])
        ->and($split->payerRemainder->minor)->toBe(240000);
});

it('leaves the payer one öre below zero when five people split three', function (): void {
    $ratios = MonthSplitter::equalRatios([1, 2, 3, 4, 5], SPLIT_PAYER);
    $line = MonthSplitter::line(splitSek(3), splitSek(0), $ratios);
    $split = splitMonth([3], [2, 3, 4, 5], [onShare(2), onShare(3), onShare(4), onShare(5)]);

    expect(array_map(fn (Money $part): int => $part->minor, $line->parts))->toBe([2 => 1, 3 => 1, 4 => 1, 5 => 1])
        ->and($line->payerPart->minor)->toBe(-1)
        ->and(effectiveTransfers($split))->toBe([2 => 1, 3 => 1, 4 => 1, 5 => 1])
        ->and($split->payerRemainder->minor)->toBe(-1);
});
