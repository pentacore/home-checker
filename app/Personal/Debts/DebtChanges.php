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
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * What `DebtEditor`, `LoanEditor` and those beside them have in common, and only they use: the lock a change starts with, what
 * is refused of any debt, and the lines of the open months that follow. Call it inside the transaction of the change.
 */
final readonly class DebtChanges
{
    public function __construct(private OpenMonthSync $sync, private PaymentEditor $payments) {}

    /**
     * Stores a new debt with its first plan. What it owes is for the caller to add, before `start()`.
     *
     * @throws PersonalChangeRefused when the person has too many debts, a card would be shared, or the plan or the category does not fit
     * @throws ModelNotFoundException when the person is gone by now
     */
    public function create(User $owner, #[SensitiveParameter] DebtDraft|CollectedDraft $draft, DebtKind $kind, string $currency): PersonalDebt
    {
        $current = OwnerLock::acquire(User::query()->whereKey($owner->id));
        throw_if($current->personalDebts()->count() >= DebtEditor::MAX_DEBTS, PersonalChangeRefused::tooManyDebts());
        throw_if($draft->shared && $kind->isCard(), PersonalChangeRefused::cardIsNotShared());
        $this->refuseUnlessFits($kind, $draft->plan);
        PersonalCategory::refuseUnlessUsable($current, $draft->categoryId);

        $debt = $current->personalDebts()->create([
            'name' => $draft->name,
            'kind' => $kind,
            'currency' => $currency,
            'comment' => $draft->comment,
            'shared' => $draft->shared,
            'category_id' => $draft->choosesCategory ? $draft->categoryId : PersonalCategory::ofDebts($current),
            // Of a collected debt it is told of each loan.
            'is_new' => $draft instanceof DebtDraft && $draft->isNew,
        ]);
        $this->putPlan($debt, $draft->plan);

        return $debt;
    }

    /**
     * After all of a new debt is stored: its lines, in place of those of a payment it replaces, which ends before the first
     * payment of the debt.
     *
     * @throws PersonalChangeRefused when the payment cannot be replaced
     * @throws ModelNotFoundException when the payment is gone by now
     */
    public function start(PersonalDebt $debt, CarbonImmutable $dueFrom, ?PersonalPayment $replaces): void
    {
        if ($replaces instanceof PersonalPayment) {
            $this->payments->replace($replaces, $debt, $dueFrom);
        }

        $this->sync->debt($debt);
    }

    /**
     * The debt as it is stored, read under the lock on its owner.
     *
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function lock(string $id): PersonalDebt
    {
        $owner = OwnerLock::acquire(User::query()->whereHas('personalDebts', fn (Builder $debts): Builder => $debts->whereKey($id)));

        return $owner->personalDebts()->findOrFail($id);
    }

    /**
     * The debt that something entered about it belongs to, read as `lock()` does.
     *
     * @param  'balances'|'olderBalances'|'rates'|'plans'|'loans'|'loans.balances'|'loans.terms'  $relation
     *
     * @throws ModelNotFoundException when it is gone by now
     */
    public function lockOf(string $relation, string $id): PersonalDebt
    {
        $hasEntry = fn (Builder $rows): Builder => $rows->whereKey($id);
        $owner = OwnerLock::acquire(User::query()->whereHas('personalDebts.'.$relation, $hasEntry));

        return $owner->personalDebts()->whereHas($relation, $hasEntry)->firstOrFail();
    }

    public function putPlan(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan): PersonalDebtPlan
    {
        return $debt->plans()->updateOrCreate(['valid_from' => $plan->from->toDateString()], [
            'way' => $plan->way,
            // The whole bill and the minimums need no amount, and one that is not used is not kept.
            'amount_minor' => in_array($plan->way, [PaymentWay::Full, PaymentWay::Minimum], true) ? 0 : $plan->amountMinor,
            'percent' => $plan->percent,
            'interval' => $plan->interval,
            'due_from' => $plan->dueFrom->toDateString(),
            'purchases_minor' => $plan->purchasesMinor,
        ]);
    }

    /**
     * @param  'month'|'from'  $field  whether it is the `month` of a balance, or what something else applies `from`
     *
     * @throws PersonalChangeRefused
     */
    public function refuseBeforeStart(PersonalDebt|DebtLoan $entered, CarbonImmutable $month, string $field): void
    {
        $isCard = $entered instanceof PersonalDebt && $entered->kind->isCard();

        throw_if($month < $entered->startsFrom(), PersonalChangeRefused::beforeDebt($isCard, $field));
    }

    /**
     * New borrowing is part of a balance that comes after another. What is bought on a card is known from its bills, and all of
     * a first balance is either new or old.
     *
     * @param  int|null  $place  that of the balance among those entered together; null for one by itself
     *
     * @throws CurrencyMismatch when it is not in the currency of the balance
     * @throws PersonalChangeRefused
     */
    public function refuseUnlessCanBorrow(PersonalDebt|DebtLoan $entered, CarbonImmutable $month, #[SensitiveParameter] Money $balance, #[SensitiveParameter] ?Money $borrowed, ?int $place = null): void
    {
        if (! $borrowed instanceof Money) {
            return;
        }

        throw_if($borrowed->currency !== $balance->currency, CurrencyMismatch::between($balance->currency, $borrowed->currency));

        if ($borrowed->minor === 0) {
            return;
        }

        $isCard = $entered instanceof PersonalDebt && $entered->kind->isCard();
        $isFirst = $entered->balances()->where('month', '<', $month->toDateString())->doesntExist();
        throw_if($isCard || $isFirst || $borrowed->minor > $balance->minor, PersonalChangeRefused::borrowedNotHere($place));
    }

    /**
     * @throws PersonalChangeRefused
     */
    public function refuseUnlessFits(DebtKind $kind, #[SensitiveParameter] DebtPlan $plan): void
    {
        $intervals = $kind->isCard() || $kind === DebtKind::Collected ? [PaymentInterval::Month] : [PaymentInterval::Month, PaymentInterval::Quarter];
        $fits = $plan->way->fits($kind) && in_array($plan->interval, $intervals, true)
            && ($kind->isCard() || $plan->purchasesMinor === 0)
            && ($kind !== DebtKind::Collected || $plan->dueFrom->equalTo($plan->from));

        throw_unless($fits, PersonalChangeRefused::wayDoesNotFit());
        throw_if($plan->dueFrom < $plan->from, PersonalChangeRefused::dueBeforeStart());
    }

    /**
     * What a closed month has frozen does not change, and what was paid was paid by the plan and rate of its month. From the
     * month a debt moved it is another one that is paid.
     *
     * @param  list<string>  $months  first days of the months something starts or stops applying from
     * @param  bool  $whenPaid  whether an actual amount settles the month too
     *
     * @throws PersonalChangeRefused
     */
    public function refuseIfSettled(PersonalDebt $debt, #[SensitiveParameter] array $months, bool $whenPaid): void
    {
        throw_if(array_any($months, fn (string $month): bool => $debt->isMovedIn(CarbonImmutable::parse($month))), PersonalChangeRefused::debtIsMoved());
        throw_if($this->settled([$debt->id], $whenPaid)->whereHas('month', fn (Builder $query): Builder => $query->whereIn('month', $months))->exists(), PersonalChangeRefused::monthIsSettled());
    }

    /**
     * The same of any month from the given one on, closed or with an actual amount.
     *
     * @param  PersonalChangeRefused  $refusal  what to say of it
     *
     * @throws PersonalChangeRefused
     */
    public function refuseIfSettledSince(PersonalDebt $debt, CarbonImmutable $month, PersonalChangeRefused $refusal): void
    {
        throw_if($this->settled([$debt->id], whenPaid: true)->whereRelation('month', 'month', '>=', $month->toDateString())->exists(), $refusal);
    }

    /**
     * After a change of what is entered about a debt: the lines follow, unless it leaves an ended card owing.
     *
     * @throws PersonalChangeRefused
     */
    public function follow(PersonalDebt $debt): void
    {
        $this->refuseIfEndedOwing($debt, PersonalChangeRefused::endedCardWouldOwe());
        $this->sync->debt($debt);
    }

    /**
     * By what was paid as well as what is planned, as it is stored now. A card that moved is judged as if it had not, since the
     * move can be undone.
     *
     * @param  PersonalChangeRefused  $refusal  what to say of it
     *
     * @throws PersonalChangeRefused
     */
    public function refuseIfEndedOwing(PersonalDebt $debt, PersonalChangeRefused $refusal): void
    {
        if ($debt->ended_from instanceof CarbonImmutable) {
            $this->refuseIfLeftOwing($debt, DebtForecasts::for($debt->user)->withoutMove($debt), $refusal);
        }
    }

    /**
     * @param  PersonalChangeRefused  $refusal  what to say of it
     *
     * @throws PersonalChangeRefused when the debt is an ended card, and the forecast leaves something owed on it
     */
    public function refuseIfLeftOwing(PersonalDebt $debt, #[SensitiveParameter] DebtForecast $forecast, PersonalChangeRefused $refusal): void
    {
        throw_if($debt->ended_from instanceof CarbonImmutable && $forecast->outcome !== DebtOutcome::PaidOff, $refusal);
    }

    /**
     * The loans that owe something, from the month on, that the minimums never pay: asked before a change, which is not refused
     * for them. So loans that lack a minimum can get theirs one at a time. Those that are changed are left out, to be judged.
     *
     * @return list<string> their ids
     */
    public function withoutMinimum(PersonalDebt $debt, CarbonImmutable $from, DebtLoan ...$changed): array
    {
        $ids = array_map(fn (DebtLoan $loan): string => $loan->id, $changed);

        return array_values(array_diff(DebtForecasts::for($debt->user)->loansWithoutMinimum($debt, $from), $ids));
    }

    /**
     * After a change. The loans share one payment, so a change of one can leave another owing when the minimums take over.
     *
     * @param  list<string>  $before  what `withoutMinimum()` gave before it
     *
     * @throws PersonalChangeRefused when any other loan lacks a minimum
     */
    public function refuseWithoutMinimum(PersonalDebt $debt, CarbonImmutable $from, #[SensitiveParameter] array $before): void
    {
        throw_if(array_diff($this->withoutMinimum($debt, $from), $before) !== [], PersonalChangeRefused::loanNeedsMinimum());
    }

    /**
     * The latest month in which each debt has something that keeps it from moving then: a balance, a line that is closed or paid,
     * or a purchase marked with it. A few queries for them all.
     *
     * @param  list<PersonalDebt>  $debts  with their balances
     * @return array<string, CarbonImmutable> by the debt's id
     */
    public function latestEntries(#[SensitiveParameter] array $debts): array
    {
        $ids = array_map(fn (PersonalDebt $debt): string => $debt->id, $debts);
        $months = array_fill_keys($ids, []);

        foreach ($debts as $debt) {
            $months[$debt->id] = $debt->balances->map(fn (PersonalDebtBalance $balance): CarbonImmutable => $balance->month)->all();
        }

        foreach ($this->settled($ids, whenPaid: true)->with('month')->get() as $line) {
            $months[(string) $line->personal_debt_id][] = $line->month->month;
        }

        foreach (PersonalExpense::query()->whereIn('personal_debt_id', $ids)->get(['personal_debt_id', 'spent_on']) as $expense) {
            $months[(string) $expense->personal_debt_id][] = $expense->spent_on->startOfMonth();
        }

        foreach (CardMark::query()->whereIn('personal_debt_id', $ids)->with(['entry', 'card.rates'])->get() as $mark) {
            if ($mark->counts()) {
                $months[$mark->personal_debt_id][] = $mark->entry->occurred_on->startOfMonth();
            }
        }

        return array_map(max(...), array_filter($months, fn (array $all): bool => $all !== []));
    }

    /**
     * Whether the card has paid an own expense or something in the ledger, from a month on or at all. A mark that someone
     * else's change of the entry made count for nothing is none.
     */
    public function hasPurchase(PersonalDebt $card, ?CarbonImmutable $from = null): bool
    {
        $day = $from?->toDateString();
        $own = PersonalExpense::query()->where('personal_debt_id', $card->id)->when($day, fn (Builder $expenses): Builder => $expenses->where('spent_on', '>=', $day));

        return $own->exists()
            || CardMark::query()->where('personal_debt_id', $card->id)
                ->whereHas('entry', fn (Builder $entries): Builder => $entries->when($day, fn (Builder $entries): Builder => $entries->where('occurred_on', '>=', $day)))
                ->with(['entry', 'card.rates'])->get()
                ->contains(fn (CardMark $mark): bool => $mark->counts());
    }

    public static function assertPlan(#[SensitiveParameter] DebtPlan $plan): void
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

    /**
     * @param  list<string>  $debtIds
     * @return Builder<PersonalMonthLine>
     */
    private function settled(#[SensitiveParameter] array $debtIds, bool $whenPaid): Builder
    {
        return PersonalMonthLine::query()->whereIn('personal_debt_id', $debtIds)
            ->where(fn (Builder $line): Builder => $line
                ->whereRelation('month', 'status', MonthStatus::Closed)
                ->when($whenPaid, fn (Builder $line): Builder => $line->orWhereNotNull('actual_minor')));
    }
}
