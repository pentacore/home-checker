<?php

declare(strict_types=1);

namespace App\Households;

use App\Costs\ContributionKind;
use App\Costs\CostMonth;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\HouseholdParticipants;
use App\Costs\MonthParties;
use App\Costs\MonthRefresher;
use App\Costs\MonthStatus;
use App\Costs\Participant;
use App\Costs\ParticipantSync;
use App\Households\Exceptions\ContributionRefused;
use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Changes what a member contributes from a month on, and brings the open months from then in line.
 *
 * Each change is one transaction: it locks the household so that no month can open meanwhile, then the stored months from
 * the start month on, in month order, and decides everything under those locks. Whatever is refused leaves nothing behind.
 */
final readonly class ContributionEditor
{
    public function __construct(private ParticipantSync $participants, private MonthRefresher $refresher) {}

    /**
     * Sets what a member contributes from the month `$from` is in, in place of a contribution that starts in the same month.
     *
     * @param  Money|null  $amount  Per month, for a `fixed` contribution and no other, in the household's currency.
     * @param  Money|null  $income  An income to add from the same month, with a `share` only.
     *
     * @throws ContributionRefused when a month from then on is closed, a transfer it changes is received, an income is missing, or the member is deactivated
     * @throws ValidationException when the member already has an income from that date
     */
    public function set(User $member, CarbonImmutable $from, ContributionKind $kind, ?Money $amount, ?Money $income = null): MemberContribution
    {
        throw_if(($kind === ContributionKind::Fixed) !== ($amount instanceof Money), InvalidArgumentException::class, 'A fixed contribution, and no other, has an amount.');
        throw_if($income instanceof Money && $kind !== ContributionKind::Share, InvalidArgumentException::class, 'Only a share takes an income with it.');

        $from = $from->startOfMonth();

        return DB::transaction(function () use ($member, $from, $kind, $amount, $income): MemberContribution {
            [$household, $current] = $this->lock($member);

            foreach (array_filter([$amount, $income]) as $money) {
                throw_if($money->currency !== $household->base_currency, CurrencyMismatch::between($household->base_currency, $money->currency));
            }

            throw_unless($current->isActive(), ContributionRefused::deactivated($current));
            $months = $this->lockMonths($household, $from);

            if ($income instanceof Money) {
                $this->addIncome($current, $from, $income);
            }

            $contribution = MemberContribution::put($current, $from, $kind, $amount, $household->base_currency);
            $this->apply($household, $current, $from, $months);

            return $contribution;
        });
    }

    /**
     * Ends a member's contribution: `$lastMonth` is the last month they contribute to. Later versions go, whether or not
     * they have begun. Works for a deactivated member, and does nothing for one who contributes nothing from then on.
     *
     * @throws ContributionRefused when a month after the last one is closed, or a transfer in one of them is received
     */
    public function end(User $member, CarbonImmutable $lastMonth): void
    {
        $from = $lastMonth->startOfMonth()->addMonth();

        DB::transaction(function () use ($member, $from): void {
            [$household, $current] = $this->lock($member);

            $later = $current->contributions()->where('valid_from', '>', $from->toDateString())->orderBy('valid_from')->get();
            $inForce = $current->contributions()->where('valid_from', '<=', $from->toDateString())->orderByDesc('valid_from')->first();

            if ($later->push(...array_filter([$inForce]))->every(fn (MemberContribution $version): bool => $version->kind === ContributionKind::None)) {
                return;
            }

            $months = $this->lockMonths($household, $from);
            MemberContribution::deleteAfter($current, $from);
            MemberContribution::put($current, $from, ContributionKind::None, null, $household->base_currency);
            $this->apply($household, $current, $from, $months);
        });
    }

    /**
     * Deletes a contribution, so that the one before it applies from its start month on; without one the member
     * contributes nothing.
     *
     * @throws ContributionRefused when a month from its start on is closed, a transfer it changes is received, the share before it lacks an income, or the member is deactivated
     * @throws ModelNotFoundException when the contribution is gone by now
     */
    public function remove(MemberContribution $contribution): void
    {
        DB::transaction(function () use ($contribution): void {
            [$household, $current] = $this->lock($contribution->user);
            $stored = $current->contributions()->findOrFail($contribution->id);

            // What a deactivation ended would start again.
            throw_unless($current->isActive(), ContributionRefused::deactivated($current));

            $months = $this->lockMonths($household, $stored->valid_from);
            $stored->delete();
            $this->apply($household, $current, $stored->valid_from, $months);
        });
    }

    /**
     * The member's household, locked, and the member as they are now.
     *
     * @return array{Household, User}
     */
    private function lock(User $member): array
    {
        $household = Household::lockAgainstOpening((int) $member->household_id);

        return [$household, $household->members()->findOrFail($member->id)];
    }

    /**
     * The household's stored months from `$from` on, locked in month order, all of them open. The closed ones are looked
     * for under the locks, since closing a month takes only the month's own.
     *
     * @return Collection<int, CostMonth>
     *
     * @throws ContributionRefused when one is closed, that is when `$from` is not after the latest closed month
     */
    private function lockMonths(Household $household, CarbonImmutable $from): Collection
    {
        $months = $household->costMonths()->with('payer')->where('month', '>=', $from->toDateString())->orderBy('month')->lockForUpdate()->get();

        throw_if($months->contains(fn (CostMonth $month): bool => $month->status === MonthStatus::Closed), ContributionRefused::closedMonth());

        return $months;
    }

    private function addIncome(User $member, CarbonImmutable $from, Money $income): void
    {
        if ($member->incomes()->where('valid_from', $from->toDateString())->exists()) {
            // The field of the request the API takes the income in.
            throw ValidationException::withMessages(['income_minor' => __('The member already has an income from this date.')]);
        }

        $member->incomes()->create(['amount' => $income, 'valid_from' => $from->toDateString()]);
    }

    /**
     * Brings the months in line with the contributions as they are now stored. A month the member pays for is left alone:
     * there their contribution is dormant.
     *
     * @param  Collection<int, CostMonth>  $months  Every stored month from `$from` on, locked and open.
     */
    private function apply(Household $household, User $member, CarbonImmutable $from, Collection $months): void
    {
        $people = HouseholdParticipants::for($household);
        $affected = $months->reject(fn (CostMonth $month): bool => $month->payer_id === $member->id);

        foreach ($affected as $month) {
            $parties = $people->inMonth($month->month, $month->payer);

            $this->requireIncomes($member, $parties, $month->month);
            $this->participants->sync($month, $parties);
        }

        // The payer now is who the first month that is not opened yet will have.
        $payer = $household->payer;
        $next = $from;

        while ($months->contains(fn (CostMonth $month): bool => $month->month->equalTo($next))) {
            $next = $next->addMonth();
        }

        if ($payer instanceof User && $payer->id !== $member->id) {
            $this->requireIncomes($member, $people->inMonth($next, $payer), $next);
        }

        $this->refresher->refreshAll($household, $affected);
    }

    private function shares(User $member, MonthParties $parties): bool
    {
        return array_any($parties->participants, fn (Participant $participant): bool => $participant->userId === $member->id && $participant->kind === ContributionKind::Share);
    }

    /**
     * Makes sure that a month the member has a share in can be split.
     *
     * @throws ContributionRefused naming the one of the member and the payer who has no income in force on the first day of the month
     * @throws MonthCannotBePlanned when someone else on a share has none, or the incomes add up to zero
     */
    private function requireIncomes(User $member, MonthParties $parties, CarbonImmutable $month): void
    {
        if (! $this->shares($member, $parties)) {
            return;
        }

        foreach ([$member, $parties->payer] as $person) {
            throw_unless($person->hasIncomeOn($month), ContributionRefused::noIncome($person, $month));
        }

        $parties->incomeShares($parties->incomes(), $month);
    }
}
