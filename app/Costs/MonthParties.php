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
 * The people of a month: the payer, who pays the bills, and the participants, who transfer to them.
 *
 * `partner` is the other person of a month of two, for the code that still splits every month between two.
 */
final class MonthParties
{
    /**
     * The one participant of a month of two.
     *
     * @throws MonthCannotBePlanned when not exactly one person takes part besides the payer
     */
    public User $partner {
        get => count($this->others) === 1 ? $this->others[0] : throw MonthCannotBePlanned::notTwoMembers();
    }

    /**
     * @param  list<User>  $others  The members behind `$participants`, by id.
     * @param  list<Participant>  $participants  Everyone who takes part besides the payer, by user id.
     */
    private function __construct(
        public readonly User $payer,
        private readonly array $others,
        public readonly array $participants,
    ) {}

    /**
     * @param  list<User>  $others  The members behind `$participants`, by id.
     * @param  list<Participant>  $participants  By user id.
     */
    public static function of(User $payer, array $others, array $participants): self
    {
        return new self($payer, $others, $participants);
    }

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

        return self::ofTwo($payer, $partner);
    }

    /**
     * The two people a stored month was opened for, whoever pays the bills now.
     */
    public static function ofMonth(CostMonth $month): self
    {
        return self::ofTwo($month->payer, $month->partner);
    }

    /**
     * The payer and everyone on a share, by id: the people the shared costs are divided between.
     *
     * @return Collection<int, User>
     */
    public function sharers(): Collection
    {
        $fixed = array_column(
            array_filter($this->participants, fn (Participant $participant): bool => $participant->kind !== ContributionKind::Share),
            'userId',
        );

        return collect([$this->payer, ...$this->others])
            ->reject(fn (User $member): bool => in_array($member->id, $fixed, true))
            ->sortBy('id')
            ->values();
    }

    /**
     * Every income version of the sharers.
     *
     * @return Collection<int, MemberIncome>
     */
    public function incomes(): Collection
    {
        return MemberIncome::query()->whereIn('user_id', $this->sharers()->pluck('id'))->get();
    }

    /**
     * The sharers' income shares for the month a date is in, from incomes that are already loaded.
     *
     * @param  Collection<int, MemberIncome>  $incomes  Every income version of the sharers (`incomes()`).
     * @return array<int, string> The shares by user id, as `IncomeShare::fromIncomes` gives them.
     *
     * @throws MonthCannotBePlanned when a member has no income in force then, or the incomes add up to zero
     */
    public function incomeShares(Collection $incomes, CarbonImmutable $month): array
    {
        $first = $month->startOfMonth();

        try {
            // The members go in by id, as the contract of the income share says.
            return IncomeShare::fromIncomes($this->sharers(), $incomes, $first);
        } catch (IncomeShareUnavailable $incomeShareUnavailable) {
            throw $incomeShareUnavailable->member instanceof User
                ? MonthCannotBePlanned::noIncome($incomeShareUnavailable->member, $first)
                : MonthCannotBePlanned::zeroIncome($first);
        }
    }

    /**
     * A month of two: the other person takes a share.
     */
    private static function ofTwo(User $payer, User $partner): self
    {
        return new self($payer, [$partner], [new Participant($partner->id, ContributionKind::Share, null)]);
    }
}
