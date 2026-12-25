<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\OwnerLock;
use App\Personal\PaymentInterval;
use App\Personal\PersonalLimits;
use App\Personal\PersonalPayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

/**
 * The only way to change a person's debts and what is entered about them: balances, rates and how they are paid.
 *
 * Each change is one transaction that first locks the owner's row in `users`, and then goes by the rows as they are stored,
 * never by the model it was given. It writes and locks nothing of the household. Whatever is refused leaves nothing behind.
 *
 * A text, amount, percent or month the tables are not for is the caller's mistake, stopped here and not by the database,
 * whose errors repeat the row in the logs. Every text and amount in a signature is a `SensitiveParameter`, so that the stack
 * trace of a failure does not log it either.
 */
final readonly class DebtEditor
{
    /** The most debts a person may have. The text of `PersonalChangeRefused::tooManyDebts()` has the same number. */
    public const int MAX_DEBTS = 50;

    /**
     * Adds a debt with its first balance, rate and plan. Its kind and currency never change.
     *
     * @throws PersonalChangeRefused when the person has too many debts, a card would be shared, or the plan does not fit
     * @throws ModelNotFoundException when the person is gone by now
     */
    public function create(User $owner, #[SensitiveParameter] DebtDraft $draft, ?PersonalPayment $replaces = null): PersonalDebt
    {
        throw_if($replaces instanceof PersonalPayment, LogicException::class, 'A debt cannot replace a payment yet.');

        PersonalLimits::assertTexts($draft->name, $draft->comment);
        PersonalLimits::assertAmount($draft->balance);
        PersonalLimits::assertMonth($draft->month);
        $this->assertRate($draft->rate);
        $this->assertPlan($draft->plan);
        throw_unless($draft->rate->from->equalTo($draft->month) && $draft->plan->from->equalTo($draft->month), InvalidArgumentException::class, 'The first rate and plan start in the month of the balance.');

        return DB::transaction(function () use ($owner, $draft): PersonalDebt {
            $current = OwnerLock::acquire(User::query()->whereKey($owner->id));
            throw_if($current->personalDebts()->count() >= self::MAX_DEBTS, PersonalChangeRefused::tooManyDebts());
            throw_if($draft->shared && $draft->kind->isCard(), PersonalChangeRefused::cardIsNotShared());
            $this->refuseUnlessFits($draft->kind, $draft->plan);

            $debt = $current->personalDebts()->create([
                'name' => $draft->name,
                'kind' => $draft->kind,
                'currency' => $draft->balance->currency,
                'comment' => $draft->comment,
                'shared' => $draft->shared,
            ]);
            $this->putBalance($debt, $draft->month, $draft->balance);
            $this->putRate($debt, $draft->rate);
            $this->putPlan($debt, $draft->plan);

            return $debt;
        });
    }

    /**
     * Changes the given fields of a debt, and leaves the others as they are stored: what another request changed in the
     * meantime is not put back. `ended_from` is the first month a card is no longer used, or null to take it up again.
     *
     * @param  array{name?: string, comment?: string|null, shared?: bool, ended_from?: CarbonImmutable|null}  $changes
     *
     * @throws PersonalChangeRefused when a card would be shared, or cannot be ended from the month
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function change(PersonalDebt $debt, #[SensitiveParameter] array $changes): void
    {
        $endedFrom = ($changes['ended_from'] ?? null)?->startOfMonth();

        if ($endedFrom instanceof CarbonImmutable) {
            PersonalLimits::assertMonth($endedFrom);
        }

        DB::transaction(function () use ($debt, $changes, $endedFrom): void {
            $current = $this->lockDebt($debt->id);
            $name = $changes['name'] ?? $current->name;
            $comment = array_key_exists('comment', $changes) ? $changes['comment'] : $current->comment;
            $shared = $changes['shared'] ?? $current->shared;
            PersonalLimits::assertTexts($name, $comment);
            throw_if($shared && $current->kind->isCard(), PersonalChangeRefused::cardIsNotShared());

            // An end that stays what it was is not judged again.
            if ($endedFrom instanceof CarbonImmutable && $current->ended_from?->equalTo($endedFrom) !== true) {
                $this->refuseUnlessEnds($current, $endedFrom);
            }

            $current->update([
                'name' => $name,
                'comment' => $comment,
                'shared' => $shared,
                'ended_from' => array_key_exists('ended_from', $changes) ? $endedFrom?->toDateString() : $current->ended_from,
            ]);
        });
    }

    /**
     * Sets what is owed before the payment of a month, in place of a balance of the same month.
     *
     * @throws CurrencyMismatch when the amount is not in the currency of the debt
     * @throws PersonalChangeRefused when the month is before the debt, or a card has ended by then
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function setBalance(PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] Money $balance): PersonalDebtBalance
    {
        $month = $month->startOfMonth();
        PersonalLimits::assertAmount($balance);
        PersonalLimits::assertMonth($month);

        return DB::transaction(function () use ($debt, $month, $balance): PersonalDebtBalance {
            $current = $this->lockDebt($debt->id);
            throw_if($balance->currency !== $current->currency, CurrencyMismatch::between($current->currency, $balance->currency));
            $this->refuseBeforeStart($current, $month);
            throw_if($current->ended_from instanceof CarbonImmutable && $month >= $current->ended_from, PersonalChangeRefused::outsideDebt());

            return $this->putBalance($current, $month, $balance);
        });
    }

    /**
     * Deletes a balance, so that the debt goes on from the one before it.
     *
     * @throws PersonalChangeRefused when it is the only one
     * @throws ModelNotFoundException when the balance is gone by now
     */
    public function removeBalance(PersonalDebtBalance $balance): void
    {
        DB::transaction(function () use ($balance): void {
            $current = $this->lockDebtOf('balances', $balance->id);
            $stored = $current->balances()->findOrFail($balance->id);
            throw_if($current->balances()->count() === 1, PersonalChangeRefused::onlyEntry());

            $stored->delete();
        });
    }

    /**
     * Sets the interest and the fee from a month on, in place of a rate that starts in the same month. It moves no payment.
     *
     * A card that is ended takes one from its end month on too: it counts when the card is taken up again.
     *
     * @throws PersonalChangeRefused when the month is before the debt
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function setRate(PersonalDebt $debt, #[SensitiveParameter] DebtRate $rate): PersonalDebtRate
    {
        $this->assertRate($rate);

        return DB::transaction(function () use ($debt, $rate): PersonalDebtRate {
            $current = $this->lockDebt($debt->id);
            $this->refuseBeforeStart($current, $rate->from);

            return $this->putRate($current, $rate);
        });
    }

    /**
     * Deletes a rate, so that the one before it applies from its month on.
     *
     * @throws PersonalChangeRefused when it is the first one
     * @throws ModelNotFoundException when the rate is gone by now
     */
    public function removeRate(PersonalDebtRate $rate): void
    {
        DB::transaction(function () use ($rate): void {
            $current = $this->lockDebtOf('rates', $rate->id);
            $stored = $current->rates()->findOrFail($rate->id);
            throw_if($current->rates()->firstOrFail()->is($stored), PersonalChangeRefused::onlyEntry());

            $stored->delete();
        });
    }

    /**
     * Sets how the debt is paid from a month on, in place of a plan that starts in the same month, and with `$replaceLater`
     * of every later one too.
     *
     * A card that is ended takes one from its end month on too: it counts when the card is taken up again.
     *
     * @throws PersonalChangeRefused when the month is before the debt, or the plan does not fit it
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function setPlan(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan, bool $replaceLater): PersonalDebtPlan
    {
        $this->assertPlan($plan);

        return DB::transaction(function () use ($debt, $plan, $replaceLater): PersonalDebtPlan {
            $current = $this->lockDebt($debt->id);
            $this->refuseBeforeStart($current, $plan->from);
            $this->refuseUnlessFits($current->kind, $plan);

            if ($replaceLater) {
                $current->plans()->where('valid_from', '>', $plan->from->toDateString())->delete();
            }

            return $this->putPlan($current, $plan);
        });
    }

    /**
     * Deletes a plan, so that the one before it applies from its month on.
     *
     * @throws PersonalChangeRefused when it is the first one
     * @throws ModelNotFoundException when the plan is gone by now
     */
    public function removePlan(PersonalDebtPlan $plan): void
    {
        DB::transaction(function () use ($plan): void {
            $current = $this->lockDebtOf('plans', $plan->id);
            $stored = $current->plans()->findOrFail($plan->id);
            throw_if($current->plans()->firstOrFail()->is($stored), PersonalChangeRefused::onlyEntry());

            $stored->delete();
        });
    }

    /**
     * Ends a card: from the month on it is no longer used.
     *
     * @throws PersonalChangeRefused when it is not a card, something is owed by then, or it has a balance from the month on
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function end(PersonalDebt $debt, CarbonImmutable $from): void
    {
        $this->change($debt, ['ended_from' => $from]);
    }

    /**
     * Takes up a card that was ended.
     *
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function resume(PersonalDebt $debt): void
    {
        $this->change($debt, ['ended_from' => null]);
    }

    /**
     * Deletes a debt entered by mistake, with all that is entered about it.
     *
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function delete(PersonalDebt $debt): void
    {
        DB::transaction(function () use ($debt): void {
            $this->lockDebt($debt->id)->delete();
        });
    }

    /**
     * The debt as it is stored, read under the lock on its owner.
     */
    private function lockDebt(string $id): PersonalDebt
    {
        $owner = OwnerLock::acquire(User::query()->whereHas('personalDebts', fn (Builder $debts): Builder => $debts->whereKey($id)));

        return $owner->personalDebts()->findOrFail($id);
    }

    /**
     * The debt that a balance, rate or plan belongs to, read as `lockDebt()` does.
     *
     * @param  'balances'|'rates'|'plans'  $relation
     */
    private function lockDebtOf(string $relation, string $id): PersonalDebt
    {
        $hasEntry = fn (Builder $rows): Builder => $rows->whereKey($id);
        $owner = OwnerLock::acquire(User::query()->whereHas('personalDebts.'.$relation, $hasEntry));

        return $owner->personalDebts()->whereHas($relation, $hasEntry)->firstOrFail();
    }

    private function putBalance(PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] Money $balance): PersonalDebtBalance
    {
        return $debt->balances()->updateOrCreate(['month' => $month->toDateString()], ['balance_minor' => $balance->minor]);
    }

    private function putRate(PersonalDebt $debt, #[SensitiveParameter] DebtRate $rate): PersonalDebtRate
    {
        return $debt->rates()->updateOrCreate(
            ['valid_from' => $rate->from->toDateString()],
            ['percent' => $rate->percent, 'fee_minor' => $rate->feeMinor],
        );
    }

    private function putPlan(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan): PersonalDebtPlan
    {
        return $debt->plans()->updateOrCreate(['valid_from' => $plan->from->toDateString()], [
            'way' => $plan->way,
            // The whole bill needs no amount, and one that is not used is not kept.
            'amount_minor' => $plan->way === PaymentWay::Full ? 0 : $plan->amountMinor,
            'percent' => $plan->percent,
            'interval' => $plan->interval,
            'due_from' => $plan->dueFrom->toDateString(),
            'purchases_minor' => $plan->purchasesMinor,
        ]);
    }

    /**
     * @throws PersonalChangeRefused
     */
    private function refuseBeforeStart(PersonalDebt $debt, CarbonImmutable $month): void
    {
        throw_if($month < $debt->startsFrom(), PersonalChangeRefused::outsideDebt());
    }

    /**
     * @throws PersonalChangeRefused
     */
    private function refuseUnlessFits(DebtKind $kind, #[SensitiveParameter] DebtPlan $plan): void
    {
        $intervals = $kind->isCard() ? [PaymentInterval::Month] : [PaymentInterval::Month, PaymentInterval::Quarter];
        $fits = $plan->way->fits($kind) && in_array($plan->interval, $intervals, true) && ($kind->isCard() || $plan->purchasesMinor === 0);

        throw_unless($fits, PersonalChangeRefused::wayDoesNotFit());
        throw_if($plan->dueFrom < $plan->from, PersonalChangeRefused::dueBeforeStart());
    }

    /**
     * @throws PersonalChangeRefused
     */
    private function refuseUnlessEnds(PersonalDebt $debt, CarbonImmutable $from): void
    {
        throw_unless($debt->kind->isCard(), PersonalChangeRefused::onlyCardsEnd());
        throw_if($debt->balances()->where('month', '>=', $from->toDateString())->exists(), PersonalChangeRefused::outsideDebt());

        $debt->ended_from = $from;
        $forecast = DebtProjector::project($debt->terms(), CarbonImmutable::now());
        throw_if($forecast->outcome !== DebtOutcome::PaidOff, PersonalChangeRefused::cardHasDebt());
    }

    private function assertRate(#[SensitiveParameter] DebtRate $rate): void
    {
        PersonalLimits::assertMonth($rate->from);
        PersonalLimits::assertPercent($rate->percent, 4);
        PersonalLimits::assertMinor($rate->feeMinor);
    }

    private function assertPlan(#[SensitiveParameter] DebtPlan $plan): void
    {
        PersonalLimits::assertMonth($plan->from);
        PersonalLimits::assertMonth($plan->dueFrom);
        PersonalLimits::assertMinor($plan->amountMinor);
        PersonalLimits::assertMinor($plan->purchasesMinor);
        throw_if(($plan->percent !== null) !== ($plan->way === PaymentWay::Lowest), InvalidArgumentException::class, 'A percent is for the lowest amount of a bill, and only for that.');

        if ($plan->percent !== null) {
            PersonalLimits::assertPercent($plan->percent, 2);
        }
    }
}
