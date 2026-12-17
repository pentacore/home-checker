<?php

declare(strict_types=1);

use App\Ledger\Exceptions\InvalidLedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\ShareSplitter;
use App\Ledger\SplitMode;
use App\Money\Money;
use Tests\TestCase;

uses(TestCase::class);

function splitMember(int $id): Party
{
    return Party::of(PartyType::Member, $id);
}

function splitContact(int $id): Party
{
    return Party::of(PartyType::Contact, $id);
}

/**
 * @param  array<string, Money>  $shares
 * @return array<string, int>
 */
function splitMinors(array $shares): array
{
    return array_map(fn (Money $money): int => $money->minor, $shares);
}

it('has a stable key that reads back to the party', function (): void {
    expect(splitMember(3)->key())->toBe('member:3')
        ->and(splitContact(12)->key())->toBe('contact:12')
        ->and(Party::fromKey('contact:12')->equals(splitContact(12)))->toBeTrue()
        ->and(Party::fromKey('member:3')->type)->toBe(PartyType::Member)
        ->and(Party::fromKey('member:3')->id)->toBe(3);
});

it('refuses a malformed party key', function (string $key): void {
    Party::fromKey($key);
})->with(['', 'member', 'member:', 'member:x', 'robot:3', 'member:0', 'member:-1', 'member:3:4'])->throws(InvalidLedgerEntry::class);

it('splits equally with the remainder to the earlier parties', function (): void {
    $shares = (new ShareSplitter)->split(Money::of(100, 'SEK'), SplitMode::Equal, [
        ['party' => splitMember(1)],
        ['party' => splitMember(2)],
        ['party' => splitContact(1)],
    ]);

    expect(splitMinors($shares))->toBe(['member:1' => 34, 'member:2' => 33, 'contact:1' => 33])
        ->and($shares['member:1']->currency)->toBe('SEK');
});

it('keeps fixed amounts that sum to the total', function (): void {
    $shares = (new ShareSplitter)->split(Money::of(1000, 'EUR'), SplitMode::Amounts, [
        ['party' => splitContact(1), 'amount_minor' => 400],
        ['party' => splitMember(1), 'amount_minor' => 300],
        ['party' => splitMember(2), 'amount_minor' => 300],
    ]);

    expect(splitMinors($shares))->toBe(['contact:1' => 400, 'member:1' => 300, 'member:2' => 300]);
});

it('rejects fixed amounts that do not sum to the total', function (): void {
    expect(fn (): array => (new ShareSplitter)->split(Money::of(1000, 'SEK'), SplitMode::Amounts, [
        ['party' => splitMember(1), 'amount_minor' => 400],
        ['party' => splitMember(2), 'amount_minor' => 500],
    ]))->toThrow(InvalidLedgerEntry::class);
});

it('splits percentages with 33.33, 33.33 and 33.34 exactly', function (): void {
    $shares = (new ShareSplitter)->split(Money::of(10000, 'SEK'), SplitMode::Percentages, [
        ['party' => splitMember(1), 'percent' => '33.33'],
        ['party' => splitMember(2), 'percent' => '33.33'],
        ['party' => splitContact(1), 'percent' => '33.34'],
    ]);

    expect(splitMinors($shares))->toBe(['member:1' => 3333, 'member:2' => 3333, 'contact:1' => 3334]);

    $odd = (new ShareSplitter)->split(Money::of(1001, 'SEK'), SplitMode::Percentages, [
        ['party' => splitMember(1), 'percent' => '33.33'],
        ['party' => splitMember(2), 'percent' => '33.33'],
        ['party' => splitContact(1), 'percent' => '33.34'],
    ]);

    expect(array_sum(splitMinors($odd)))->toBe(1001);
});

it('rejects percentages that do not sum to 100', function (array $percents): void {
    $parts = [];

    foreach ($percents as $index => $percent) {
        $parts[] = ['party' => splitMember($index + 1), 'percent' => $percent];
    }

    expect(fn (): array => (new ShareSplitter)->split(Money::of(1000, 'SEK'), SplitMode::Percentages, $parts))
        ->toThrow(InvalidLedgerEntry::class);
})->with([
    'short' => [['50', '49.99']],
    'over' => [['50', '50.01']],
    'thirds' => [['33.33', '33.33', '33.33']],
]);

it('rejects duplicates, empty lists and negative inputs', function (): void {
    $splitter = new ShareSplitter;
    $total = Money::of(1000, 'SEK');

    expect(fn (): array => $splitter->split($total, SplitMode::Equal, []))->toThrow(InvalidLedgerEntry::class)
        ->and(fn (): array => $splitter->split($total, SplitMode::Equal, [['party' => splitMember(1)], ['party' => splitMember(1)]]))->toThrow(InvalidLedgerEntry::class)
        ->and(fn (): array => $splitter->split($total, SplitMode::Amounts, [['party' => splitMember(1), 'amount_minor' => 1100], ['party' => splitMember(2), 'amount_minor' => -100]]))->toThrow(InvalidLedgerEntry::class)
        ->and(fn (): array => $splitter->split($total, SplitMode::Amounts, [['party' => splitMember(1)]]))->toThrow(InvalidLedgerEntry::class)
        ->and(fn (): array => $splitter->split($total, SplitMode::Percentages, [['party' => splitMember(1), 'percent' => '110'], ['party' => splitMember(2), 'percent' => '-10']]))->toThrow(InvalidLedgerEntry::class)
        ->and(fn (): array => $splitter->split($total, SplitMode::Percentages, [['party' => splitMember(1), 'percent' => 'abc'], ['party' => splitMember(2), 'percent' => '100']]))->toThrow(InvalidLedgerEntry::class)
        ->and(fn (): array => $splitter->split($total, SplitMode::Percentages, [['party' => splitMember(1), 'percent' => '0'], ['party' => splitMember(2), 'percent' => '100']]))->toThrow(InvalidLedgerEntry::class)
        ->and(fn (): array => $splitter->split($total, SplitMode::Percentages, [['party' => splitMember(1)]]))->toThrow(InvalidLedgerEntry::class)
        ->and(fn (): array => $splitter->split(Money::of(-1, 'SEK'), SplitMode::Equal, [['party' => splitMember(1)]]))->toThrow(InvalidLedgerEntry::class);
});

it('always sums to the total', function (int $total, int $count): void {
    $parts = [];

    for ($i = 1; $i <= $count; $i++) {
        $parts[] = ['party' => splitMember($i)];
    }

    $shares = (new ShareSplitter)->split(Money::of($total, 'SEK'), SplitMode::Equal, $parts);

    expect($shares)->toHaveCount($count)
        ->and(array_sum(splitMinors($shares)))->toBe($total);
})->with(function (): array {
    $cases = [];

    foreach ([1, 2, 7, 99, 101, 99999999] as $total) {
        foreach ([1, 2, 3, 7] as $count) {
            $cases["{$total} over {$count}"] = [$total, $count];
        }
    }

    return $cases;
});

it('sums to the total for percentages over odd totals', function (int $total): void {
    $shares = (new ShareSplitter)->split(Money::of($total, 'SEK'), SplitMode::Percentages, [
        ['party' => splitMember(1), 'percent' => '12.5'],
        ['party' => splitMember(2), 'percent' => '37.25'],
        ['party' => splitContact(3), 'percent' => '50.25'],
    ]);

    expect(array_sum(splitMinors($shares)))->toBe($total);
})->with([1, 3, 99, 99999999]);
