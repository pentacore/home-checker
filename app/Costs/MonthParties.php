<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Households\IncomeShare;
use App\Households\IncomeShareUnavailable;
use App\Households\MemberIncome;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The people of a month: the payer, who pays the bills, and the participants, who transfer to them.
 */
final readonly class MonthParties
{
    /**
     * @param  list<User>  $others  The members behind `$participants`, by id.
     * @param  list<Participant>  $participants  Everyone who takes part besides the payer, by user id.
     */
    private function __construct(
        public User $payer,
        private array $others,
        public array $participants,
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
     * The people a stored month was opened for, with what the month says about their transfers, whoever pays the bills
     * and whatever anyone contributes now.
     */
    public static function ofMonth(CostMonth $month): self
    {
        $currency = $month->household->base_currency;

        return new self(
            $month->payer,
            array_values($month->participants->map(fn (CostMonthMember $member): User => $member->user)->all()),
            array_values($month->participants->map(fn (CostMonthMember $member): Participant => $member->toParticipant($currency))->all()),
        );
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
     * The sharers' income shares for the month a date is in, from incomes that are already loaded. A payer who is the
     * only sharer carries everything and needs no income.
     *
     * @param  Collection<int, MemberIncome>  $incomes  Every income version of the sharers (`incomes()`), or of more people.
     * @return array<int, string> The shares by user id, as `IncomeShare::fromIncomes` gives them.
     *
     * @throws MonthCannotBePlanned when one of several sharers has no income in force then, or the incomes add up to zero
     */
    public function incomeShares(Collection $incomes, CarbonImmutable $month): array
    {
        $sharers = $this->sharers();

        if ($sharers->count() === 1) {
            return [$this->payer->id => '1.0000000000'];
        }

        $first = $month->startOfMonth();

        try {
            // The members go in by id, as the contract of the income share says.
            return IncomeShare::fromIncomes($sharers, $incomes, $first);
        } catch (IncomeShareUnavailable $incomeShareUnavailable) {
            throw $incomeShareUnavailable->member instanceof User
                ? MonthCannotBePlanned::noIncome($incomeShareUnavailable->member, $first)
                : MonthCannotBePlanned::zeroIncome($first);
        }
    }

    /**
     * The ratio of each non-payer sharer for a cost with the given rule.
     *
     * @param  array<int, string>  $incomeShares  `incomeShares()`; only an income share split looks at them.
     * @return array<int, string>
     */
    public function ratios(SplitRule $rule, array $incomeShares): array
    {
        return $rule->ratios($incomeShares, array_values($this->sharers()->map(fn (User $sharer): int => $sharer->id)->all()), $this->payer->id);
    }
}
