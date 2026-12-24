<?php

declare(strict_types=1);

use App\Costs\ContributionKind;
use App\Costs\LineSplit;
use App\Costs\MonthSplit;
use App\Costs\MonthSplitter;
use App\Costs\Participant;
use App\Money\Money;
use Carbon\CarbonImmutable;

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

/**
 * Months of two people, with the figures the calculator of 1.2.0 gave them (it split every month between a payer and
 * one other person). They were written out from it before it was removed and must never change.
 */
it('gives two people exactly the figures of 1.2.0', function (int $rounding, ?int $override, array $rows, array $figures): void {
    $lines = [];
    $total = 0;
    $fromSavings = 0;

    foreach ($rows as [$base, $savings, $ratio, $part]) {
        $line = MonthSplitter::line(splitSek($base), splitSek($savings), [2 => $ratio]);
        $lines[] = $line;
        $total += $base;
        $fromSavings += $savings;

        expect($line->parts[2]->minor)->toBe($part)
            ->and($line->payerPart->minor)->toBe($base - $savings - $part)
            ->and($line->ratios)->toBe([2 => $ratio]);
    }

    $split = MonthSplitter::month($lines, splitSek($total), splitSek($fromSavings), splitSek($rounding), [
        new Participant(2, ContributionKind::Share, null, $override === null ? null : splitSek($override), 'Paid by hand.'),
    ]);
    $transfer = $split->transfers[0];

    expect([$split->total->minor, $split->shared->minor, $transfer->parts->minor, $transfer->calculated->minor, $transfer->effective->minor, $split->payerRemainder->minor])->toBe($figures)
        ->and($split->fromSavings->minor)->toBe($fromSavings)
        ->and($split->fixedTotal->minor)->toBe(0)
        ->and($transfer->reduction->minor)->toBe(0)
        ->and($transfer->override?->minor)->toBe($override)
        ->and($transfer->overrideReason)->toBe($override === null ? null : 'Paid by hand.');
})->with([
    // Rounding step, override, lines as [base, savings, ratio, part], and
    // [total, shared, parts, calculated, effective, payer remainder].
    'seed 4' => [1000, 997279, [[720526, 0, '0.5000000000', 360263], [1110296, 30879, '0.6242808954', 673859]], [1830822, 1799943, 1034122, 1035000, 997279, 802664]],
    'seed 6' => [10000, null, [[2393193, 0, '0.7366805386', 1763019], [2085588, 0, '0.5000000000', 1042794], [665148, 0, '0.7366805386', 490002], [1547477, 0, '0.7366805386', 1139996]], [6691406, 6691406, 4435811, 4440000, 4440000, 2251406]],
    'seed 7' => [10000, 3083470, [[1974830, 0, '0.3827817647', 755929], [2258252, 0, '0.5000000000', 1129126]], [4233082, 4233082, 1885055, 1890000, 3083470, 1149612]],
    'seed 11' => [10000, 14512, [[1951076, 0, '0.7521046425', 1467413]], [1951076, 1951076, 1467413, 1470000, 14512, 1936564]],
    'seed 13' => [10000, 1023257, [[1239746, 0, '0.5000000000', 619873], [1859854, 0, '0.5000000000', 929927], [92412, 0, '0.5000000000', 46206], [2816589, 0, '0.5000000000', 1408295], [2294590, 0, '0.2431491410', 557928]], [8303191, 8303191, 3562229, 3570000, 1023257, 7279934]],
    'seed 14' => [1, null, [[1747111, 0, '0.2208467563', 385844], [1561371, 0, '0.5000000000', 780686], [515434, 417898, '0.5000000000', 48768], [921828, 0, '0.2208467563', 203583], [2845332, 0, '0.2208467563', 628382]], [7591076, 7173178, 2047263, 2047263, 2047263, 5125915]],
    'seed 15' => [1000, null, [[1849527, 0, '0.5000000000', 924764]], [1849527, 1849527, 924764, 925000, 925000, 924527]],
    'seed 16' => [1000, 2854183, [[2174134, 0, '0.7792279209', 1694146], [858819, 0, '0.7792279209', 669216], [1649428, 0, '0.5000000000', 824714], [55350, 0, '0.5000000000', 27675], [1680675, 0, '0.5000000000', 840338], [609521, 581227, '0.7792279209', 22047]], [7027927, 6446700, 4078136, 4079000, 2854183, 3592517]],
    'seed 18' => [1, 573710, [[1111706, 0, '0.8207430954', 912425]], [1111706, 1111706, 912425, 912425, 573710, 537996]],
    'seed 27' => [10000, 1012115, [[2552130, 1335799, '0.2673823763', 325225], [1792370, 0, '0.2673823763', 479248], [732791, 0, '0.2673823763', 195935], [2341142, 0, '0.2673823763', 625980], [124424, 0, '0.2673823763', 33269]], [7542857, 6207058, 1659657, 1660000, 1012115, 5194943]],
    'seed 28' => [1, 85571, [[1119866, 1040361, '0.9528157441', 75754], [1393695, 1370112, '0.9528157441', 22470], [2026233, 1699644, '0.9528157441', 311179], [283214, 180741, '0.5000000000', 51237]], [4823008, 532150, 460640, 460640, 85571, 446579]],
    'seed 31' => [1000, 426920, [[1409521, 0, '0.1617737426', 228023]], [1409521, 1409521, 228023, 229000, 426920, 982601]],
    'seed 32' => [10000, null, [[2343772, 1023221, '0.5000000000', 660276], [1386012, 706936, '0.5000000000', 339538], [704735, 0, '0.1264660183', 89125], [824569, 0, '0.5000000000', 412285]], [5259088, 3528931, 1501224, 1510000, 1510000, 2018931]],
    'seed 34' => [1, 210461, [[383627, 0, '0.8093547937', 310490], [252474, 0, '0.8093547937', 204341], [1078074, 0, '0.5000000000', 539037]], [1714175, 1714175, 1053868, 1053868, 210461, 1503714]],
    'seed 40' => [10000, 7239942, [[1769477, 505246, '0.5000000000', 632116], [1968306, 303354, '0.5000000000', 832476], [2868244, 0, '0.5000000000', 1434122], [252154, 0, '0.4561587526', 115022], [102985, 0, '0.5000000000', 51493], [1098933, 0, '0.4561587526', 501288]], [8060099, 7251499, 3566517, 3570000, 7239942, 11557]],
    'seed 43' => [10000, null, [[1015390, 0, '0.5000000000', 507695], [1324216, 0, '0.9419781956', 1247383], [373618, 0, '0.5000000000', 186809], [1834741, 0, '0.9419781956', 1728286], [1086676, 0, '0.9419781956', 1023625], [1423896, 0, '0.9419781956', 1341279]], [7058537, 7058537, 6035077, 6040000, 6040000, 1018537]],
    'seed 45' => [1, 1941479, [[982267, 54803, '0.5834571723', 541136], [1366523, 0, '0.5000000000', 683262]], [2348790, 2293987, 1224398, 1224398, 1941479, 352508]],
    'seed 46' => [1, 1972603, [[1689953, 0, '0.6431308989', 1086861], [909973, 0, '0.6431308989', 585232], [2668980, 0, '0.5000000000', 1334490]], [5268906, 5268906, 3006583, 3006583, 1972603, 3296303]],
    'seed 48' => [10000, 498202, [[1484935, 0, '0.5000000000', 742468], [93332, 0, '0.5000000000', 46666], [476031, 411728, '0.5000000000', 32152], [1727855, 0, '0.5000000000', 863928]], [3782153, 3370425, 1685214, 1690000, 498202, 2872223]],
    'seed 49' => [1000, 902554, [[326707, 0, '0.5000000000', 163354], [1406326, 1053211, '0.6769344938', 239036], [1750291, 308697, '0.5000000000', 720797]], [3483324, 2121416, 1123187, 1124000, 902554, 1218862]],
]);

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
