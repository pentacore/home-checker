<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Households\Household;
use App\Households\IncomeShare;
use App\Households\IncomeShareUnavailable;
use App\Households\MemberIncome;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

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

    /**
     * The two people a stored month was opened for, whoever pays the bills now.
     */
    public static function ofMonth(CostMonth $month): self
    {
        return new self($month->payer, $month->partner);
    }

    /**
     * Every income version of the two members.
     *
     * @return Collection<int, MemberIncome>
     */
    public function incomes(): Collection
    {
        return MemberIncome::query()->whereIn('user_id', [$this->payer->id, $this->partner->id])->get();
    }

    /**
     * The members' income shares for the month a date is in, from incomes that are already loaded.
     *
     * @param  Collection<int, MemberIncome>  $incomes  Every income version of the two members (`incomes()`).
     * @return array<int, string> The shares by user id, as `IncomeShare::fromIncomes` gives them.
     *
     * @throws MonthCannotBePlanned when a member has no income in force then, or the incomes add up to zero
     */
    public function incomeShares(Collection $incomes, CarbonImmutable $month): array
    {
        $first = $month->startOfMonth();

        try {
            // The members go in by id, as the contract of the income share says.
            return IncomeShare::fromIncomes(collect([$this->payer, $this->partner])->sortBy('id')->values(), $incomes, $first);
        } catch (IncomeShareUnavailable $incomeShareUnavailable) {
            throw $incomeShareUnavailable->member instanceof User
                ? MonthCannotBePlanned::noIncome($incomeShareUnavailable->member, $first)
                : MonthCannotBePlanned::zeroIncome($first);
        }
    }
}
