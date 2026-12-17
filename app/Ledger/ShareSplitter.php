<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Ledger\Exceptions\InvalidLedgerEntry;
use App\Money\Money;

/**
 * Divides a total between parties by one of the split modes. The shares always add up to the total to the minor unit:
 * an equal or percentage split is allocated with the largest remainder method (ties to the earlier party), and fixed
 * amounts are only accepted when they already add up.
 */
final readonly class ShareSplitter
{
    /**
     * @param  list<array{party: Party, amount_minor?: int, percent?: string}>  $parts
     * @return array<string, Money> The share of each party, in the order of `$parts`, keyed by `Party::key()`.
     *
     * @throws InvalidLedgerEntry for a negative total, no parts, a party twice, an amount or percentage that is missing or not allowed, or shares that do not add up
     */
    public function split(Money $total, SplitMode $mode, array $parts): array
    {
        throw_if($total->minor < 0, InvalidLedgerEntry::totalNotPositive());
        throw_if($parts === [], InvalidLedgerEntry::emptyShares());

        $keys = array_map(fn (array $part): string => $part['party']->key(), $parts);

        throw_if(count(array_unique($keys)) !== count($keys), InvalidLedgerEntry::duplicateParty());

        $amounts = match ($mode) {
            SplitMode::Equal => $total->allocate(array_fill(0, count($parts), '1')),
            SplitMode::Amounts => $this->fixed($total, $parts),
            SplitMode::Percentages => $total->allocate($this->percentages($parts)),
        };

        return array_combine($keys, $amounts);
    }

    /**
     * @param  list<array{party: Party, amount_minor?: int, percent?: string}>  $parts
     * @return list<Money>
     */
    private function fixed(Money $total, array $parts): array
    {
        $shares = [];
        $sum = 0;

        foreach ($parts as $part) {
            $minor = $part['amount_minor'] ?? null;

            throw_unless(is_int($minor) && $minor >= 0, InvalidLedgerEntry::invalidAmount());

            $shares[] = Money::of($minor, $total->currency);
            $sum += $minor;
        }

        throw_if($sum !== $total->minor, InvalidLedgerEntry::amountsMismatch());

        return $shares;
    }

    /**
     * @param  list<array{party: Party, amount_minor?: int, percent?: string}>  $parts
     * @return list<string>
     */
    private function percentages(array $parts): array
    {
        $percents = [];
        $sum = '0';

        foreach ($parts as $part) {
            $percent = $part['percent'] ?? null;

            if (! is_string($percent) || preg_match('/^\d+(?:\.\d+)?$/', $percent) !== 1 || ! is_numeric($percent) || bccomp($percent, '0', 10) <= 0) {
                throw InvalidLedgerEntry::invalidPercentage();
            }

            $percents[] = $percent;
            $sum = bcadd($sum, $percent, 10);
        }

        throw_if(bccomp($sum, '100', 10) !== 0, InvalidLedgerEntry::percentagesMismatch());

        return $percents;
    }
}
