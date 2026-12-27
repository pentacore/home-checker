<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\CardMark;
use App\Personal\OpenMonthSync;
use App\Personal\PersonalCategory;
use App\Personal\PersonalLimits;
use App\Personal\PersonalPayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The only way to change a person's debts and what is entered about them: balances, rates and how they are paid. The loans of
 * a collected debt, which has no balances or rates of its own, are changed with `LoanEditor`, and such a debt is made there.
 *
 * Each change is one transaction that first locks the owner's row in `users`, and then goes by the rows as they are stored,
 * never by the model it was given. The lines of the open months follow in the same transaction (`OpenMonthSync`). It writes
 * and locks nothing of the household. Nothing is changed from a month that is settled, or from the one the debt moved into
 * another (`DebtMoves`), and no change leaves an ended card owing: only what was really paid can do that. Whatever is refused
 * leaves nothing behind.
 *
 * A text, amount, percent or month the tables are not for is the caller's mistake, stopped here and not by the database,
 * whose own log repeats the row. Every text and amount in a signature is a `SensitiveParameter`, so that the stack
 * trace of a failure does not log it either.
 */
final readonly class DebtEditor
{
    /** The most debts a person may have. The text of `PersonalChangeRefused::tooManyDebts()` has the same number. */
    public const int MAX_DEBTS = 50;

    public function __construct(private DebtChanges $changes, private DebtMoves $moves, private OpenMonthSync $sync) {}

    /**
     * Adds a debt with its first balance, rate and plan. Its kind and currency never change. A payment it replaces ends before
     * the first payment of the debt, so that nothing is counted twice.
     *
     * @throws PersonalChangeRefused when the person has too many debts, a card would be shared, the plan or the category does not fit, it is a collected debt, or the payment cannot be replaced
     * @throws ModelNotFoundException when the person or the payment is gone by now
     */
    public function create(User $owner, #[SensitiveParameter] DebtDraft $draft, ?PersonalPayment $replaces = null): PersonalDebt
    {
        $this->refuseCollected($draft->kind);
        PersonalLimits::assertTexts($draft->name, $draft->comment);
        PersonalLimits::assertAmount($draft->balance);
        PersonalLimits::assertMonth($draft->month);
        $this->assertRate($draft->rate);
        DebtChanges::assertPlan($draft->plan);
        throw_unless($draft->rate->from->equalTo($draft->month) && $draft->plan->from->equalTo($draft->month), InvalidArgumentException::class, 'The first rate and plan start in the month of the balance.');

        return DB::transaction(function () use ($owner, $draft, $replaces): PersonalDebt {
            $debt = $this->changes->create($owner, $draft, $draft->kind, $draft->balance->currency);
            $this->putBalance($debt, $draft->month, $draft->balance);
            $this->putRate($debt, $draft->rate);
            $this->changes->start($debt, $draft->plan->dueFrom, $replaces);

            return $debt;
        });
    }

    /**
     * Changes the given fields of a debt, and leaves the others as they are stored: what another request changed in the
     * meantime is not put back. `ended_from` is the first month a card is no longer used, or null to take it up again. `is_new`
     * is only for the history, so it can be changed whatever is closed, and no line follows it.
     *
     * @param  array{name?: string, comment?: string|null, shared?: bool, ended_from?: CarbonImmutable|null, category_id?: int|null, is_new?: bool}  $changes
     *
     * @throws PersonalChangeRefused when a card would be shared, or cannot be ended from the month or has moved, the category cannot be chosen, or it would be new but is collected or has older balances
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function change(PersonalDebt $debt, #[SensitiveParameter] array $changes): void
    {
        $endedFrom = ($changes['ended_from'] ?? null)?->startOfMonth();

        if ($endedFrom instanceof CarbonImmutable) {
            PersonalLimits::assertMonth($endedFrom);
        }

        DB::transaction(function () use ($debt, $changes, $endedFrom): void {
            $current = $this->changes->lock($debt->id);
            throw_if(array_key_exists('ended_from', $changes) && $current->isMoved(), PersonalChangeRefused::debtIsMoved());
            $name = $changes['name'] ?? $current->name;
            $comment = array_key_exists('comment', $changes) ? $changes['comment'] : $current->comment;
            $shared = $changes['shared'] ?? $current->shared;
            $categoryId = array_key_exists('category_id', $changes) ? $changes['category_id'] : $current->category_id;
            PersonalLimits::assertTexts($name, $comment);
            PersonalCategory::refuseUnlessUsable($current->user, $categoryId, $current->category_id);
            throw_if($shared && $current->kind->isCard(), PersonalChangeRefused::cardIsNotShared());

            $isNew = $changes['is_new'] ?? $current->is_new;

            if ($isNew && ! $current->is_new) {
                throw_if($current->kind === DebtKind::Collected, PersonalChangeRefused::collectedIsNotNew());
                throw_if($current->olderBalances()->exists(), PersonalChangeRefused::newDebtHasOlder(isMarked: true));
            }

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
                'is_new' => $isNew,
            ]);

            if ($ends) {
                $this->changes->refuseIfEndedOwing($current, PersonalChangeRefused::cardHasDebt());
            }

            if (array_keys($changes) !== ['is_new']) {
                $this->sync->debt($current);
            }
        });
    }

    /**
     * Sets what is owed before the payment of a month, in place of a balance of the same month and what was borrowed with that.
     *
     * @param  Money|null  $borrowed  how much of it is new borrowing, for the history alone; null for nothing
     *
     * @throws CurrencyMismatch when an amount is not in the currency of the debt
     * @throws PersonalChangeRefused when the debt is collected, the month is before it or its line is closed, a card has ended by then, an ended one would owe, or something is borrowed on a card, with the first balance or above the balance
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function setBalance(PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] Money $balance, #[SensitiveParameter] ?Money $borrowed = null): PersonalDebtBalance
    {
        $month = $month->startOfMonth();
        PersonalLimits::assertAmount($balance);
        PersonalLimits::assertMonth($month);

        if ($borrowed instanceof Money) {
            PersonalLimits::assertAmount($borrowed);
        }

        return DB::transaction(function () use ($debt, $month, $balance, $borrowed): PersonalDebtBalance {
            $current = $this->changes->lock($debt->id);
            $this->refuseCollected($current->kind);
            throw_if($balance->currency !== $current->currency, CurrencyMismatch::between($current->currency, $balance->currency));
            $this->changes->refuseBeforeStart($current, $month, 'month');
            throw_if($current->ended_from instanceof CarbonImmutable && $month >= $current->ended_from, PersonalChangeRefused::cardHasEnded());
            $this->changes->refuseIfSettled($current, [$month->toDateString()], whenPaid: false);

            $this->changes->refuseUnlessCanBorrow($current, $month, $balance, $borrowed);

            $stored = $this->putBalance($current, $month, $balance, $borrowed);
            $this->changes->follow($current);

            return $stored;
        });
    }

    /**
     * Deletes a balance, so that the debt goes on from the one before it. When it was the first, the next one is, and nothing is
     * borrowed with a first balance.
     *
     * @throws PersonalChangeRefused when it is the only one, the line of its month is closed, or an ended card would owe
     * @throws ModelNotFoundException when the balance is gone by now
     */
    public function removeBalance(PersonalDebtBalance $balance): void
    {
        DB::transaction(function () use ($balance): void {
            $current = $this->changes->lockOf('balances', $balance->id);
            $this->refuseCollected($current->kind);
            $stored = $current->balances()->findOrFail($balance->id);
            throw_if($current->balances()->count() === 1, PersonalChangeRefused::onlyEntry());
            $this->changes->refuseIfSettled($current, [$stored->month->toDateString()], whenPaid: false);

            $stored->delete();
            $current->balances()->firstOrFail()->update(['borrowed_minor' => 0]);
            $this->changes->follow($current);
        });
    }

    /**
     * Sets the interest and the fee from a month on, in place of a rate that starts in the same month. It moves no payment.
     *
     * A card that is ended takes one from its end month on too: it counts when the card is taken up again.
     *
     * @throws PersonalChangeRefused when the debt is collected, the month is before it or settled, or an ended card would owe
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function setRate(PersonalDebt $debt, #[SensitiveParameter] DebtRate $rate): PersonalDebtRate
    {
        $this->assertRate($rate);

        return DB::transaction(function () use ($debt, $rate): PersonalDebtRate {
            $current = $this->changes->lock($debt->id);
            $this->refuseCollected($current->kind);
            $this->changes->refuseBeforeStart($current, $rate->from, 'from');
            $this->changes->refuseIfSettled($current, [$rate->from->toDateString()], whenPaid: true);

            $stored = $this->putRate($current, $rate);
            $this->changes->follow($current);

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
            $current = $this->changes->lockOf('rates', $rate->id);
            $this->refuseCollected($current->kind);
            $stored = $current->rates()->findOrFail($rate->id);
            throw_if($current->rates()->firstOrFail()->is($stored), PersonalChangeRefused::onlyEntry());
            $this->changes->refuseIfSettled($current, [$stored->valid_from->toDateString()], whenPaid: true);

            $stored->delete();
            $this->changes->follow($current);
        });
    }

    /**
     * Sets how the debt is paid from a month on, in place of a plan that starts in the same month, and with `$replaceLater`
     * of every later one too.
     *
     * A card that is ended takes one from its end month on too: it counts when the card is taken up again.
     *
     * @throws PersonalChangeRefused when the month is before the debt, it or that of a replaced plan is settled, the plan does not fit, a loan lacks a minimum, or an ended card would owe
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function setPlan(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan, bool $replaceLater): PersonalDebtPlan
    {
        DebtChanges::assertPlan($plan);

        return DB::transaction(function () use ($debt, $plan, $replaceLater): PersonalDebtPlan {
            $current = $this->changes->lock($debt->id);
            $later = $this->plansReplacedBy($current, $plan, $replaceLater);

            $current->plans()->whereKey($later->modelKeys())->delete();
            $stored = $this->changes->putPlan($current, $plan);
            $this->refuseWithoutMinimum($current, $plan->from);
            $this->changes->follow($current);

            return $stored;
        });
    }

    /**
     * What the forecast would be with a plan, beside what it is. It is refused for the same reasons as `setPlan()` with
     * `$replaceLater`, which gives the forecast it shows as long as nothing else changes in between. Nothing is stored or locked.
     *
     * @throws PersonalChangeRefused as `setPlan()`, and when the debt has moved, whatever the month
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function tryPlan(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan): DebtTrial
    {
        DebtChanges::assertPlan($plan);
        $debt = PersonalDebt::query()->findOrFail($debt->id);
        throw_if($debt->isMoved(), PersonalChangeRefused::debtIsMoved());
        $later = $this->plansReplacedBy($debt, $plan, replaceLater: true);
        $forecasts = DebtForecasts::for($debt->user);
        $loans = $debt->kind === DebtKind::Collected ? $forecasts->triedLoans($debt, $plan) : null;
        throw_if($loans instanceof CollectedForecast && $forecasts->triedLoansWithoutMinimum($debt, $plan, $loans) !== [], PersonalChangeRefused::loanNeedsMinimum());
        $now = $forecasts->of($debt);
        $tried = $loans->whole ?? $forecasts->tried($debt, $plan);
        $this->changes->refuseIfLeftOwing($debt, $tried, PersonalChangeRefused::endedCardWouldOwe());
        $last = $debt->plans()->reorder('valid_from', 'desc')->first();

        return new DebtTrial(
            $debt->currency,
            $now,
            $tried,
            $last instanceof PersonalDebtPlan && DebtView::isUsedOn($debt, $now, $last->way, $last->purchases_minor),
            DebtView::isUsedOn($debt, $tried, $plan->way, $plan->purchasesMinor),
            array_values($later->map(fn (PersonalDebtPlan $plan): CarbonImmutable => $plan->valid_from)->all()),
            $loans instanceof CollectedForecast ? array_values($debt->loans->map(fn (DebtLoan $loan): array => [
                'id' => $loan->id,
                'name' => $loan->name,
                'now' => $forecasts->loans($debt)->clearedIn($loan->id),
                'tried' => $loans->clearedIn($loan->id),
            ])->all()) : [],
        );
    }

    /**
     * Deletes a plan, so that the one before it applies from its month on.
     *
     * @throws PersonalChangeRefused when it is the first one, its month is settled, or a loan would lack a minimum
     * @throws ModelNotFoundException when the plan is gone by now
     */
    public function removePlan(PersonalDebtPlan $plan): void
    {
        DB::transaction(function () use ($plan): void {
            $current = $this->changes->lockOf('plans', $plan->id);
            $stored = $current->plans()->findOrFail($plan->id);
            throw_if($current->plans()->firstOrFail()->is($stored), PersonalChangeRefused::onlyEntry());
            $this->changes->refuseIfSettled($current, [$stored->valid_from->toDateString()], whenPaid: true);

            $stored->delete();
            $this->refuseWithoutMinimum($current, $stored->valid_from);
            $this->changes->follow($current);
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
     * count goes with its card. Debts that moved into it are brought back.
     *
     * @throws PersonalChangeRefused when a line of it is in a closed month, or has an actual amount or a note, a purchase is marked with the card, or the debt has moved
     * @throws ModelNotFoundException when the debt is gone by now
     */
    public function delete(PersonalDebt $debt): void
    {
        DB::transaction(function () use ($debt): void {
            $current = $this->changes->lock($debt->id);
            throw_if($current->isMoved(), PersonalChangeRefused::debtIsMoved());
            $this->sync->removeDebt($current);
            throw_if($this->changes->hasPurchase($current), PersonalChangeRefused::cardHasPurchases());

            $this->moves->releaseAll($current);
            CardMark::query()->where('personal_debt_id', $current->id)->delete();
            $current->delete();
        });
    }

    /**
     * @throws PersonalChangeRefused when the balances and rates are those of the loans, which `LoanEditor` changes
     */
    private function refuseCollected(DebtKind $kind): void
    {
        throw_if($kind === DebtKind::Collected, PersonalChangeRefused::collectedHasLoans());
    }

    /**
     * @throws PersonalChangeRefused when a loan of a collected debt owes something, from the month on, that the minimums never pay
     */
    private function refuseWithoutMinimum(PersonalDebt $debt, CarbonImmutable $from): void
    {
        if ($debt->kind === DebtKind::Collected) {
            $this->changes->refuseWithoutMinimum($debt, $from, before: []);
        }
    }

    private function putBalance(PersonalDebt $debt, CarbonImmutable $month, #[SensitiveParameter] Money $balance, #[SensitiveParameter] ?Money $borrowed = null): PersonalDebtBalance
    {
        return $debt->balances()->updateOrCreate(['month' => $month->toDateString()], ['balance_minor' => $balance->minor, 'borrowed_minor' => $borrowed->minor ?? 0]);
    }

    private function putRate(PersonalDebt $debt, #[SensitiveParameter] DebtRate $rate): PersonalDebtRate
    {
        return $debt->rates()->updateOrCreate(
            ['valid_from' => $rate->from->toDateString()],
            ['percent' => $rate->percent, 'fee_minor' => $rate->feeMinor],
        );
    }

    /**
     * @throws PersonalChangeRefused
     */
    private function refuseUnlessCanEnd(PersonalDebt $debt, CarbonImmutable $from): void
    {
        throw_unless($debt->kind->isCard(), PersonalChangeRefused::onlyCardsEnd());
        throw_if($debt->balances()->where('month', '>=', $from->toDateString())->exists(), PersonalChangeRefused::outsideDebt());
        throw_if($this->changes->hasPurchase($debt, $from), PersonalChangeRefused::cardEndsBeforePurchase());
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
        $this->changes->refuseBeforeStart($debt, $plan->from, 'from');
        $this->changes->refuseUnlessFits($debt->kind, $plan);

        $from = $plan->from->toDateString();
        $later = $replaceLater ? $debt->plans()->where('valid_from', '>', $from)->get() : new Collection;
        $this->changes->refuseIfSettled($debt, [$from, ...array_values($later->map(fn (PersonalDebtPlan $plan): string => $plan->valid_from->toDateString())->all())], whenPaid: true);

        return $later;
    }

    private function assertRate(#[SensitiveParameter] DebtRate $rate): void
    {
        PersonalLimits::assertMonth($rate->from);
        PersonalLimits::assertPercent($rate->percent, 4);
        PersonalLimits::assertMinor($rate->feeMinor);
    }
}
