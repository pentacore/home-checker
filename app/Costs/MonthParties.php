<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Households\Household;
use App\Models\User;

/**
 * The two people a month is split between: the payer, who pays the bills, and the partner, who transfers a share.
 */
final readonly class MonthParties
{
    private function __construct(
        public User $payer,
        public User $partner,
    ) {}

    /**
     * @throws MonthCannotBePlanned when the household has no payer among its members, or does not have exactly two members
     */
    public static function for(Household $household): self
    {
        $members = $household->members()->orderBy('id')->get();
        $payer = $members->firstWhere('id', $household->payer_id);

        if (! $payer instanceof User) {
            throw MonthCannotBePlanned::noPayer();
        }

        if ($members->count() !== 2) {
            throw MonthCannotBePlanned::notTwoMembers();
        }

        $partner = $members->first(fn (User $member): bool => $member->id !== $payer->id);

        if (! $partner instanceof User) {
            throw MonthCannotBePlanned::notTwoMembers();
        }

        return new self($payer, $partner);
    }
}
