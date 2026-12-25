<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Costs\MonthStatus;
use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\CardMark;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\OpenMonthSync;
use App\Personal\OwnerLock;
use App\Personal\PaymentEditor;
use App\Personal\PaymentInterval;
use App\Personal\PersonalCategory;
use App\Personal\PersonalLimits;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalPayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The only way to change a person's debts and what is entered about them: balances, rates and how they are paid.
 *
 * Each change is one transaction that first locks the owner's row in `users`, and then goes by the rows as they are stored,
 * never by the model it was given. The lines of the open months follow in the same transaction (`OpenMonthSync`). It writes
 * and locks nothing of the household. Nothing is changed from a month that is settled, and no change leaves an ended card
 * owing: only what was really paid can do that. Whatever is refused leaves nothing behind.
 *
 * A text, amount, percent or month the tables are not for is the caller's mistake, stopped here and not by the database,
 * whose errors repeat the row in the logs. Every text and amount in a signature is a `SensitiveParameter`, so that the stack
 * trace of a failure does not log it either.
 */
final readonly class DebtEditor
{
    /** The most debts a person may have. The text of `PersonalChangeRefused::tooManyDebts()` has the same number. */
    public const int MAX_DEBTS = 50;

    public function __construct(private OpenMonthSync $sync, private PaymentEditor $payments) {}

    /**
     * Adds a debt with its first balance, rate and plan. Its kind and currency never change. A payment it replaces ends before
     * the first payment of the debt, so that nothing is counted twice.
     *
     * @throws PersonalChangeRefused when the person has too many debts, a card would be shared, the plan or the category does not fit, or the payment cannot be replaced
     * @throws ModelNotFoundException when the person or the payment is gone by now
     */
    public function create(User $owner, #[SensitiveParameter] DebtDraft $draft, ?PersonalPayment $replaces = null): PersonalDebt
    {
        PersonalLimits::assertTexts($draft->name, $draft->comment);
        PersonalLimits::assertAmount($draft->balance);
        PersonalLimits::assertMonth($draft->month);
        $this->assertRate($draft->rate);
        $this->assertPlan($draft->plan);
        throw_unless($draft->rate->from->equalTo($draft->month) && $draft->plan->from->equalTo($draft->month), InvalidArgumentException::class, 'The first rate and plan start in the month of the balance.');

        return DB::transaction(function () use ($owner, $draft, $replaces): PersonalDebt {
            $current = OwnerLock::acquire(User::query()->whereKey($owner->id));
            throw_if($current->personalDebts()->count() >= self::MAX_DEBTS, PersonalChangeRefused::tooManyDebts());
            throw_if($draft->shared && $draft->kind->isCard(), PersonalChangeRefused::cardIsNotShared());
            $this->refuseUnlessFits($draft->kind, $draft->plan);
            PersonalCategory::refuseUnlessUsable($current, $draft->categoryId);

            $debt = $current->personalDebts()->create([
                'name' => $draft->name,
                'kind' => $draft->kind,
                'currency' => $draft->balance->currency,
                'comment' => $draft->comment,
                'shared' => $draft->shared,
                'category_id' => $draft->choosesCategory ? $draft->categoryId : PersonalCategory::ofDebts($current),
            ]);
            $this->putBalance($debt, $draft->month, $draft->balance);
            $this->putRate($debt, $draft->rate);
            $this->putPlan($debt, $draft->plan);

            if ($replaces instanceof PersonalPayment) {
                $this->payments->replace($replaces, $debt, $draft->plan->dueFrom);
            }

            $this->sync->debt($debt);

            return $debt;
        });
    }

    /**
     * Changes the given fields of a debt, and leaves the others as they are stored: what another request changed in the
     * meantime is not put back. `ended_from` is the first month a card is no longer used, or null to take it up again.
     *
     * @param  array{name?: string, comment?: string|null, shared?: bool, ended_from?: CarbonImmutable|null, category_id?: int|null}  $changes
     *
     * @throws PersonalChangeRefused when a card would be shared, or cannot be ended from the month, or the category cannot be chosen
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
            $categoryId = array_key_exists('category_id', $changes) ? $changes['category_id'] : $current->category_id;
            PersonalLimits::assertTexts($name, $comment);
            PersonalCategory::refuseUnlessUsable($current->user, $categoryId, $current->category_id);
            throw_if($shared && $current->kind->isCard(), PersonalChangeRefused::cardIsNotShared());

            // An end that stays what it was is not judged again.
            $ends = $endedFrom instanceof CarbonImmutable && $current->ended_from?->equalTo($endedFrom) !== true;

            if ($ends) {
                $this->refuseUnlessCanEnd($current, $endedFrom);
            }

            $current->update([
                'name' => $name,
                'comment' => $comment,
                'shared' => $shared,
                'ended_from' => array_key_exists('ended_from', $changes) ? $endedFrom?->toDateString() : $current->ended_from,
                'category_id' => $categoryId,
            ]);

            if ($ends) {
                $this->refuseIfEndedOwing($current, PersonalChangeRefused::cardHasDebt());
            }

            $this->sync->debt($current);
        });
    }

    /**
     * Sets what is owed before the payment of a month, in place of a balance of the same month.
     *
     * @throws CurrencyMismatch when the amount is not in the currency of the debt
     * @throws PersonalChangeRefused when the month is before the debt or its line is closed, a card has ended by then, or an ended one would owe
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
            $this->refuseBeforeStart($current, $month, isBalance: true);
            throw_if($current->ended_from instanceof CarbonImmutable && $month >= $current->ended_from, PersonalChangeRefused::cardHasEnded());

            $this->refuseIfSettled($current, [$month->toDateString()], whenPaid: false);

            $stored = $this->putBalance($current, $month, $balance);
            $this->follow($current);

            return $stored;
        });
    }

    /**
     * Deletes a balance, so that the debt goes on from the one before it.
     *
     * @throws PersonalChangeRefused when it is the only one, the line of its month is closed, or an ended card would owe
     * @throws ModelNotFoundException when the balance is gone by now
     */
    public function removeBalance(PersonalDebtBalance $balance): void
    {
        DB::transaction(function () use ($balance): void {
            $current = $this->lockDebtOf('balances', $balance->id);
            $stored = $current->balances()->findOrFail($balance->id);
            throw_if($current->balances()->count() === 1, PersonalChangeRefused::onlyEntry());
            $this->refuseIfSettled($current, [$stored->month->toDateString()], whenPaid: false);

            $stored->delete();
            $this->follow($current);
        });
    }

    /**
     * Sets the interest and the fee from a month on, in place of a rate that starts in the same month. It moves no payment.
     *
     * A card that is ended takes one from its end month on too: it counts when the card is taken up again.
     *
     * @throws PersonalChangeRefused when the month is before the debt or settled, or an ended card would owe
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function setRate(PersonalDebt $debt, #[SensitiveParameter] DebtRate $rate): PersonalDebtRate
    {
        $this->assertRate($rate);

        return DB::transaction(function () use ($debt, $rate): PersonalDebtRate {
            $current = $this->lockDebt($debt->id);
            $this->refuseBeforeStart($current, $rate->from);
            $this->refuseIfSettled($current, [$rate->from->toDateString()], whenPaid: true);

            $stored = $this->putRate($current, $rate);
            $this->follow($current);

            return $stored;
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
            $this->refuseIfSettled($current, [$stored->valid_from->toDateString()], whenPaid: true);

            $stored->delete();
            $this->follow($current);
        });
    }

    /**
     * Sets how the debt is paid from a month on, in place of a plan that starts in the same month, and with `$replaceLater`
     * of every later one too.
     *
     * A card that is ended takes one from its end month on too: it counts when the card is taken up again.
     *
     * @throws PersonalChangeRefused when the month is before the debt, it or that of a replaced plan is settled, the plan does not fit, or an ended card would owe
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function setPlan(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan, bool $replaceLater): PersonalDebtPlan
    {
        $this->assertPlan($plan);

        return DB::transaction(function () use ($debt, $plan, $replaceLater): PersonalDebtPlan {
            $current = $this->lockDebt($debt->id);
            $later = $this->plansReplacedBy($current, $plan, $replaceLater);

            $current->plans()->whereKey($later->modelKeys())->delete();
            $stored = $this->putPlan($current, $plan);
            $this->follow($current);

            return $stored;
        });
    }

    /**
     * What the forecast would be with a plan, beside what it is. It is refused for the same reasons as `setPlan()` with
     * `$replaceLater`, which gives the forecast it shows as long as nothing else changes in between. Nothing is stored or locked.
     *
     * @throws PersonalChangeRefused as `setPlan()`
     */
    public function tryPlan(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan): DebtTrial
    {
        $this->assertPlan($plan);
        $later = $this->plansReplacedBy($debt, $plan, replaceLater: true);
        $forecasts = DebtForecasts::for($debt->user);
        $now = $forecasts->of($debt);
        $tried = $forecasts->tried($debt, $plan);
        $this->refuseIfLeftOwing($debt, $tried, PersonalChangeRefused::endedCardWouldOwe());
        $last = $debt->plans()->reorder('valid_from', 'desc')->first();

        return new DebtTrial(
            $debt->currency,
            $now,
            $tried,
            $last instanceof PersonalDebtPlan && DebtView::isUsedOn($debt, $now, $last->way, $last->purchases_minor),
            DebtView::isUsedOn($debt, $tried, $plan->way, $plan->purchasesMinor),
            array_values($later->map(fn (PersonalDebtPlan $plan): CarbonImmutable => $plan->valid_from)->all()),
        );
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
            $this->refuseIfSettled($current, [$stored->valid_from->toDateString()], whenPaid: true);

            $stored->delete();
            $this->follow($current);
        });
    }

    /**
     * Ends a card: from the month on it is no longer used.
     *
     * @throws PersonalChangeRefused when it is not a card, something is owed by then, or it has a balance or a purchase from the month on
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
     * Deletes a debt entered by mistake, with all that is entered about it and its lines in the open months. A mark that does not
     * count goes with its card.
     *
     * @throws PersonalChangeRefused when a line of it is in a closed month, or has an actual amount or a note, or a purchase is marked with the card
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function delete(PersonalDebt $debt): void
    {
        DB::transaction(function () use ($debt): void {
            $current = $this->lockDebt($debt->id);
            $this->sync->removeDebt($current);
            throw_if($this->hasPurchase($current), PersonalChangeRefused::cardHasPurchases());

            CardMark::query()->where('personal_debt_id', $current->id)->delete();
            $current->delete();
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
     * @param  bool  $isBalance  whether it is the `month` of a balance, not what a rate or a plan applies `from`
     *
     * @throws PersonalChangeRefused
     */
    private function refuseBeforeStart(PersonalDebt $debt, CarbonImmutable $month, bool $isBalance = false): void
    {
        throw_if($month < $debt->startsFrom(), PersonalChangeRefused::beforeDebt($debt->kind->isCard(), $isBalance ? 'month' : 'from'));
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
    private function refuseUnlessCanEnd(PersonalDebt $debt, CarbonImmutable $from): void
    {
        throw_unless($debt->kind->isCard(), PersonalChangeRefused::onlyCardsEnd());
        throw_if($debt->balances()->where('month', '>=', $from->toDateString())->exists(), PersonalChangeRefused::outsideDebt());
        throw_if($this->hasPurchase($debt, $from), PersonalChangeRefused::cardEndsBeforePurchase());
    }

    /**
     * Whether the card has paid an own expense or something in the ledger, from a month on or at all. A mark that someone
     * else's change of the entry made count for nothing is none.
     */
    private function hasPurchase(PersonalDebt $card, ?CarbonImmutable $from = null): bool
    {
        $day = $from?->toDateString();
        $own = PersonalExpense::query()->where('personal_debt_id', $card->id)->when($day, fn (Builder $expenses): Builder => $expenses->where('spent_on', '>=', $day));

        return $own->exists()
            || CardMark::query()->where('personal_debt_id', $card->id)
                ->whereHas('entry', fn (Builder $entries): Builder => $entries->when($day, fn (Builder $entries): Builder => $entries->where('occurred_on', '>=', $day)))
                ->with(['entry', 'card.rates'])->get()
                ->contains(fn (CardMark $mark): bool => $mark->counts());
    }

    /**
     * The later plans that go when a plan is set, none unless `$replaceLater`, the earliest first.
     *
     * @return Collection<int, PersonalDebtPlan>
     *
     * @throws PersonalChangeRefused when the plan cannot be set, or a later one cannot go
     */
    private function plansReplacedBy(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan, bool $replaceLater): Collection
    {
        $this->refuseBeforeStart($debt, $plan->from);
        $this->refuseUnlessFits($debt->kind, $plan);
        $from = $plan->from->toDateString();
        $later = $replaceLater ? $debt->plans()->where('valid_from', '>', $from)->get() : new Collection;
        $this->refuseIfSettled($debt, [$from, ...array_values($later->map(fn (PersonalDebtPlan $plan): string => $plan->valid_from->toDateString())->all())], whenPaid: true);

        return $later;
    }

    /**
     * After a change of a balance, a rate or a plan: the lines follow, unless it leaves an ended card owing.
     *
     * @throws PersonalChangeRefused
     */
    private function follow(PersonalDebt $debt): void
    {
        $this->refuseIfEndedOwing($debt, PersonalChangeRefused::endedCardWouldOwe());
        $this->sync->debt($debt);
    }

    /**
     * By what was paid as well as what is planned, as it is stored now.
     *
     * @param  PersonalChangeRefused  $refusal  what to say of it
     *
     * @throws PersonalChangeRefused
     */
    private function refuseIfEndedOwing(PersonalDebt $debt, PersonalChangeRefused $refusal): void
    {
        if ($debt->ended_from instanceof CarbonImmutable) {
            $this->refuseIfLeftOwing($debt, DebtForecasts::for($debt->user)->of($debt), $refusal);
        }
    }

    /**
     * @param  PersonalChangeRefused  $refusal  what to say of it
     *
     * @throws PersonalChangeRefused when the debt is an ended card, and the forecast leaves something owed on it
     */
    private function refuseIfLeftOwing(PersonalDebt $debt, #[SensitiveParameter] DebtForecast $forecast, PersonalChangeRefused $refusal): void
    {
        throw_if($debt->ended_from instanceof CarbonImmutable && $forecast->outcome !== DebtOutcome::PaidOff, $refusal);
    }

    /**
     * What a closed month has frozen does not change, and what was paid was paid by the plan and rate of its month.
     *
     * @param  list<string>  $months  first days of the months something starts or stops applying from
     * @param  bool  $whenPaid  whether an actual amount settles the month too
     *
     * @throws PersonalChangeRefused
     */
    private function refuseIfSettled(PersonalDebt $debt, #[SensitiveParameter] array $months, bool $whenPaid): void
    {
        $settled = PersonalMonthLine::query()->where('personal_debt_id', $debt->id)
            ->whereHas('month', fn (Builder $query): Builder => $query->whereIn('month', $months))
            ->where(fn (Builder $line): Builder => $line
                ->whereRelation('month', 'status', MonthStatus::Closed)
                ->when($whenPaid, fn (Builder $line): Builder => $line->orWhereNotNull('actual_minor')))
            ->exists();

        throw_if($settled, PersonalChangeRefused::monthIsSettled());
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
