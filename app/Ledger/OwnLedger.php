<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Models\User;
use App\Money\Money;

/**
 * The ledger as one member sees it: the entries they are part of and what they and each other person owe each other. For
 * the API and the page of a contributor, so neither can show more than the other.
 */
final readonly class OwnLedger
{
    private function __construct(public Party $caller, private User $member) {}

    public static function of(User $member): self
    {
        return new self(Party::of(PartyType::Member, $member->id), $member);
    }

    /**
     * One page of the entries the member paid or holds a share of.
     */
    public function entries(): EntryPage
    {
        return EntryQuery::page($this->member->householdOrFail(), ['party' => $this->caller]);
    }

    /**
     * The largest first: above zero when the other owes the member, below zero when the member owes them.
     *
     * @return list<array{name: string, amount: Money}>
     */
    public function balances(): array
    {
        $household = $this->member->householdOrFail();
        $names = PartyNames::for($household);
        $own = array_filter(
            BalanceCalculator::for($household)->pairs(),
            fn (Balance $balance): bool => $balance->creditor->equals($this->caller) || $balance->debtor->equals($this->caller),
        );

        return array_map(fn (Balance $balance): array => $balance->creditor->equals($this->caller)
            ? ['name' => $names->name($balance->debtor), 'amount' => $balance->amount]
            : ['name' => $names->name($balance->creditor), 'amount' => Money::of(-$balance->amount->minor, $balance->amount->currency)],
            array_values($own));
    }
}
