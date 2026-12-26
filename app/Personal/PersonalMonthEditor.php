<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\Exceptions\MonthIsClosed;
use App\Costs\Exceptions\MonthIsOpen;
use App\Costs\MonthStatus;
use App\Currency\CurrencyConverter;
use App\Households\HouseholdPart;
use App\Households\HouseholdParts;
use App\Households\HouseholdPartState;
use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\Expenses\MonthSpending;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The only way to open a person's month, correct it and close it.
 *
 * Each change is one transaction that first locks the owner's row in `users` and then the month and the open ones, in month
 * order, as the lines of a debt in later months follow what is paid in an earlier one. It goes by the rows as
 * they are stored, never by the model it was given. It writes and locks nothing of the household. Whatever is refused leaves
 * nothing behind: a closed month refuses every change with `MonthIsClosed`, and something that is gone is a
 * `ModelNotFoundException`. Texts and amounts are kept out of messages and traces as in `PaymentEditor`.
 */
final readonly class PersonalMonthEditor
{
    public function __construct(private OpenMonthSync $sync, private CurrencyConverter $converter) {}

    /**
     * Opens the month a date is in, with a line for every payment and debt due. A month that is stored already, perhaps by another
     * request a moment ago, is given back as it is.
     *
     * @throws PersonalChangeRefused when the month has not begun, or is before the first one the person opened
     * @throws ModelNotFoundException when the person belongs to no household
     */
    public function open(User $owner, CarbonImmutable $month): PersonalMonth
    {
        $first = $month->startOfMonth();

        return DB::transaction(function () use ($owner, $first): PersonalMonth {
            $current = OwnerLock::acquire(User::query()->whereKey($owner->id));
            $stored = $this->lockMonths($current, 'month', $first->toDateString())->first(fn (PersonalMonth $month): bool => $month->month->equalTo($first));

            if ($stored instanceof PersonalMonth) {
                return $stored;
            }

            throw_unless(PersonalMonths::isOpenable($current, $first), PersonalChangeRefused::monthNotOpenable());

            $opened = $current->personalMonths()->create([
                'month' => $first,
                'status' => MonthStatus::Open,
                'base_currency' => $current->householdOrFail()->base_currency,
            ]);
            $this->sync->month($opened);

            return $opened;
        });
    }

    /**
     * Closes a month, which freezes its lines, the pay, the household's part, what was spent and moved in the ledger, and both figures.
     *
     * The household's part and the rates are looked up before anything is locked, since a rate may have to be fetched, and
     * none is fetched after that. The part that is frozen is the one read by this call, which may be another than the person
     * saw when they confirmed. Should it change after it was read, the closed month says so.
     * What was spent is read once the month is locked. The ledger is not locked, since nobody else may notice, so what changes in
     * it from then on is told in the same way.
     *
     * @param  bool  $confirmed  Whether the person knows that the household's part can still change, and that an expense still to come counts as paid.
     *
     * @throws PersonalChangeRefused when the household's part or a rate is not known, or when the part can still change or an expense is still to come and that is not confirmed
     * @throws MonthIsClosed when the month is closed already
     */
    public function close(PersonalMonth $month, bool $confirmed): void
    {
        $before = PersonalMonth::query()->with(['user', 'lines'])->findOrFail($month->id);
        throw_if($before->status === MonthStatus::Closed, MonthIsClosed::for($before->month));

        $household = HouseholdParts::of($before->user, [$before->month])[$before->month->format('Y-m')];
        $rates = new PersonalRates($this->converter);
        MonthCalculator::for($before->user, $rates)->fetchRates($before);
        $rates->seal();

        DB::transaction(function () use ($month, $confirmed, $household, $rates): void {
            $current = $this->lockOpenMonth($month->id);
            $view = MonthCalculator::for($current->user, $rates)->open($current, $household, MonthSpending::for($current->user, $current->month, $current->month)->in($current->month));

            $this->refuseUnlessKnown($view);
            $this->refuseUnlessFinal($view, $confirmed);

            foreach ($view->lines as $position => $line) {
                $current->lines[$position]->update(['base_minor' => $line->base?->minor, 'rate' => $line->rate, 'rate_date' => $line->rateDate, 'debt_left_minor' => $line->debtLeft?->minor]);
            }

            $current->update([
                'status' => MonthStatus::Closed,
                'closed_at' => now(),
                'pay_minor' => $view->pay->planned?->minor,
                'pay_source' => $view->pay->source,
                'household_state' => $household->state,
                'household_minor' => $household->amount?->minor,
                'household_incomplete' => $household->incomplete,
                'left_minor' => $view->left?->minor,
                'spread_minor' => $view->spread?->minor,
                'expenses_minor' => $view->expenses?->minor,
                'moves_minor' => $view->moves?->minor,
                'moves_out_minor' => $view->movesOut?->minor,
            ]);
        });
    }

    /**
     * Opens a closed month again: what it froze is dropped, and its lines catch up with the payments and
     * debts.
     *
     * @throws MonthIsOpen when the month is open already
     */
    public function reopen(PersonalMonth $month): void
    {
        DB::transaction(function () use ($month): void {
            $current = $this->lockMonth($month->id);
            throw_if($current->status === MonthStatus::Open, MonthIsOpen::for($current->month));

            $current->update([
                'status' => MonthStatus::Open,
                ...array_fill_keys(['closed_at', 'pay_minor', 'pay_source', 'household_state', 'household_minor', 'household_incomplete', 'left_minor', 'spread_minor', 'expenses_minor', 'moves_minor', 'moves_out_minor'], null),
            ]);
            $current->lines()->update(array_fill_keys(['base_minor', 'rate', 'rate_date', 'debt_left_minor'], null));
            $this->sync->month($current);
        });
    }

    /**
     * Sets what the person was really paid in the month, or takes it away with null.
     *
     * @throws CurrencyMismatch when the amount is not in the household's currency
     */
    public function setPayActual(PersonalMonth $month, #[SensitiveParameter] ?Money $actual): void
    {
        $this->assertAmount($actual);

        DB::transaction(function () use ($month, $actual): void {
            $current = $this->lockOpenMonth($month->id);
            throw_if($actual instanceof Money && $actual->currency !== $current->base_currency, CurrencyMismatch::between($current->base_currency, $actual->currency ?? ''));

            $current->update(['pay_actual_minor' => $actual?->minor]);
        });
    }

    /**
     * Sets what was really paid and the note of a line, null for none. A line left without an actual amount follows its
     * payment or debt again, and goes if that is not due that month any more and there is no note. What is paid on a debt changes
     * its lines in the other open months too. A line can be left for its comment in a month with nothing of the debt: it takes no
     * new amount.
     *
     * @throws PersonalChangeRefused when the amount is neither in the currency of the line nor in the household's, or is new and not in the currency of the debt, or the debt is not owed then or has moved
     */
    public function setLine(PersonalMonthLine $line, #[SensitiveParameter] ?Money $actual, #[SensitiveParameter] ?string $note): void
    {
        $note = $this->note($note);
        $this->assertAmount($actual);

        DB::transaction(function () use ($line, $actual, $note): void {
            $month = $this->lockMonthOf($line);
            $current = $month->lines()->findOrFail($line->id);
            $debt = $current->debt;

            // The amount that is stored can stay, also when the debt has been paid off in an earlier month since.
            if ($actual instanceof Money && $current->actual?->equals($actual) !== true) {
                if ($debt instanceof PersonalDebt) {
                    $this->assertTakesPayment($month, $debt, $actual, isOnLine: true);
                } else {
                    throw_unless(in_array($actual->currency, [$current->currency, $month->base_currency], true), PersonalChangeRefused::wrongCurrency());
                }
            }

            $current->update(['actual' => $actual, 'note' => $note]);

            if ($debt instanceof PersonalDebt) {
                $this->sync->debt($debt);
            } elseif ($current->personal_payment_id !== null) {
                $this->sync->payments($month);
            }
        });
    }

    /**
     * Changes what is given of the actual amount and the note of a line as `setLine()` does, and leaves the other as it is
     * stored: what another request typed in the meantime is not put back. The category of a line of its own can be changed in a
     * closed month too, when nothing else is: it is a label and no amount.
     *
     * @param  array{actual?: Money|null, note?: string|null, category_id?: int|null}  $changes
     *
     * @throws PersonalChangeRefused when `setLine()` refuses the amount, or the category cannot be chosen or the line has none of its own
     */
    public function changeLine(PersonalMonthLine $line, #[SensitiveParameter] array $changes): void
    {
        DB::transaction(function () use ($line, $changes): void {
            $labels = array_key_exists('category_id', $changes);

            if ($labels) {
                $this->categorise($line, $changes['category_id']);
            }

            if ($labels && count($changes) === 1) {
                return;
            }

            $current = $this->lockMonthOf($line)->lines()->findOrFail($line->id);
            $this->setLine(
                $current,
                array_key_exists('actual', $changes) ? $changes['actual'] : $current->actual,
                array_key_exists('note', $changes) ? $changes['note'] : $current->note,
            );
        });
    }

    /**
     * Adds a line that belongs to this month alone, in any currency.
     *
     * @throws PersonalChangeRefused when the category cannot be chosen
     */
    public function addLine(PersonalMonth $month, #[SensitiveParameter] string $name, PaymentDirection $direction, #[SensitiveParameter] Money $amount, #[SensitiveParameter] ?string $note, #[SensitiveParameter] ?int $categoryId = null): PersonalMonthLine
    {
        PersonalLimits::assertTexts($name, null);
        $note = $this->note($note);
        $this->assertAmount($amount);

        return DB::transaction(function () use ($month, $name, $direction, $amount, $note, $categoryId): PersonalMonthLine {
            $current = $this->lockOpenMonth($month->id);
            PersonalCategory::refuseUnlessUsable($current->user, $categoryId);

            return $current->lines()->create([
                'name' => $name,
                'direction' => $direction,
                'interval' => PaymentInterval::Once,
                'planned' => $amount,
                'note' => $note,
                'sort_order' => $current->nextSortOrder(),
                'category_id' => $categoryId,
            ]);
        });
    }

    /**
     * Adds an extra payment of a debt in a month it has no line in. It counts in full in both figures, and the forecast goes on
     * from it.
     *
     * @throws PersonalChangeRefused when the debt has a line in the month, is not owed then or has moved, or is in another currency
     * @throws ModelNotFoundException when the debt is gone by now, or is not that of the month's owner
     */
    public function addDebtPayment(PersonalMonth $month, PersonalDebt $debt, #[SensitiveParameter] Money $amount, #[SensitiveParameter] ?string $note): PersonalMonthLine
    {
        $note = $this->note($note);
        $this->assertAmount($amount);

        return DB::transaction(function () use ($month, $debt, $amount, $note): PersonalMonthLine {
            $current = $this->lockOpenMonth($month->id);
            $stored = $current->user->personalDebts()->findOrFail($debt->id);
            $this->assertTakesPayment($current, $stored, $amount);
            throw_if($current->lines()->where('personal_debt_id', $stored->id)->exists(), PersonalChangeRefused::debtHasLine());

            $line = new PersonalMonthLine(['actual' => $amount, 'note' => $note, 'sort_order' => $current->nextSortOrder()])->asExtraPayment($stored);
            $current->lines()->save($line);
            $this->sync->debt($stored);

            return $line;
        });
    }

    /**
     * Sets what is given of what was really paid on a debt in the month, and of the note, whether or not the debt has a line
     * there: its line is changed as `setLine()` does, and without one an amount is added as `addDebtPayment()` does. Null takes
     * either away. Without a line and an amount there is nothing to change, and a note alone is not kept.
     *
     * @param  array{amount?: Money|null, note?: string|null}  $changes
     *
     * @throws PersonalChangeRefused when the amount is not in the currency of the debt, or the debt is not owed then or has moved
     * @throws ModelNotFoundException when the debt is gone by now, or is not that of the month's owner
     */
    public function payDebt(PersonalMonth $month, PersonalDebt $debt, #[SensitiveParameter] array $changes): void
    {
        DB::transaction(function () use ($month, $debt, $changes): void {
            $current = $this->lockOpenMonth($month->id);
            $stored = $current->user->personalDebts()->findOrFail($debt->id);
            // Looked for once all is locked: another request may have added it or taken it away.
            $line = $current->lines()->where('personal_debt_id', $stored->id)->first();
            $amount = array_key_exists('amount', $changes) ? $changes['amount'] : $line?->actual;
            $note = array_key_exists('note', $changes) ? $changes['note'] : $line?->note;

            if ($line instanceof PersonalMonthLine) {
                // A line can be left for its comment in a month with nothing of the debt.
                if (($changes['amount'] ?? null) instanceof Money) {
                    $this->assertTakesPayment($current, $stored, $changes['amount']);
                }

                $this->setLine($line, $amount, $note);
            } elseif ($amount instanceof Money) {
                $this->addDebtPayment($current, $stored, $amount, $note);
            }
        });
    }

    /**
     * Removes a line that was added to the month by itself, or one that does not count: its payment is not due that month any
     * more, and nothing was paid. An extra payment of a debt goes too, and the forecast with it.
     *
     * @throws PersonalChangeRefused when the line is that of a payment and counts, or that of a debt that is due
     */
    public function removeLine(PersonalMonthLine $line): void
    {
        DB::transaction(function () use ($line): void {
            $current = $this->lockMonthOf($line)->lines()->findOrFail($line->id);
            throw_if($current->personal_payment_id !== null && $current->counts(), PersonalChangeRefused::lineOfPayment());
            $debt = $current->debt;
            throw_if($debt instanceof PersonalDebt && $current->due, PersonalChangeRefused::lineOfDebt());

            $current->delete();

            if ($debt instanceof PersonalDebt) {
                $this->sync->debt($debt);
            }
        });
    }

    /**
     * Whether something can be paid on the debt in the month at all. A refusal of what is typed on a line belongs to its amount.
     *
     * @throws PersonalChangeRefused when the amount is in another currency, or the debt has moved or is not owed then
     */
    private function assertTakesPayment(PersonalMonth $month, PersonalDebt $debt, #[SensitiveParameter] Money $amount, bool $isOnLine = false): void
    {
        throw_if($amount->currency !== $debt->currency, PersonalChangeRefused::wrongCurrency(ofDebt: true));
        throw_if($debt->isMovedIn($month->month), PersonalChangeRefused::debtIsMoved($isOnLine));

        $forecast = DebtForecasts::for($month->user)->of($debt);

        if ($forecast->month($month->month) instanceof DebtMonth) {
            return;
        }

        throw_if($isOnLine && $forecast->payoffMonth()?->lessThan($month->month) === true, PersonalChangeRefused::paidOffByThen());

        throw PersonalChangeRefused::outsideDebt($isOnLine);
    }

    /**
     * @throws PersonalChangeRefused
     */
    private function categorise(PersonalMonthLine $line, #[SensitiveParameter] ?int $categoryId): void
    {
        $month = $this->lockMonth($line->personal_month_id);
        $current = $month->lines()->findOrFail($line->id);
        throw_if($categoryId !== null && ! $current->isOwn(), PersonalChangeRefused::categoryOfLine());
        PersonalCategory::refuseUnlessUsable($month->user, $categoryId, $current->category_id);

        $current->update(['category_id' => $categoryId]);
    }

    /**
     * The month as it is stored now, locked after its owner.
     */
    private function lockMonth(int $id): PersonalMonth
    {
        $owner = OwnerLock::acquire(User::query()->whereHas('personalMonths', fn (Builder $months): Builder => $months->whereKey($id)));

        return $this->lockMonths($owner, 'id', $id)->findOrFail($id);
    }

    /**
     * The person's open months and the one asked for, if it is stored, locked in month order.
     *
     * @param  'id'|'month'  $column
     * @return Collection<int, PersonalMonth>
     */
    private function lockMonths(User $owner, #[SensitiveParameter] string $column, #[SensitiveParameter] int|string $value): Collection
    {
        return $owner->personalMonths()
            ->where(fn (Builder $months): Builder => $months->where('status', MonthStatus::Open)->orWhere($column, $value))
            ->orderBy('month')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @throws MonthIsClosed
     */
    private function lockOpenMonth(int $id): PersonalMonth
    {
        $month = $this->lockMonth($id);
        throw_if($month->status === MonthStatus::Closed, MonthIsClosed::for($month->month));

        return $month;
    }

    /**
     * The open month of a line, by the month it is stored with, which never changes.
     *
     * @throws MonthIsClosed
     */
    private function lockMonthOf(PersonalMonthLine $line): PersonalMonth
    {
        return $this->lockOpenMonth($line->personal_month_id);
    }

    /**
     * @throws PersonalChangeRefused
     */
    private function refuseUnlessKnown(PersonalMonthView $view): void
    {
        throw_if($view->household->state === HouseholdPartState::NotReady, PersonalChangeRefused::householdNotReady());

        $unconverted = array_any($view->lines, fn (PersonalLineView $line): bool => $line->counts() && ! $line->base instanceof Money);
        // With everything else known, only a rate can be missing from the spread figure.
        $spreadLacksRate = $view->left instanceof Money && ! $view->spread instanceof Money;

        throw_if($unconverted || $spreadLacksRate, PersonalChangeRefused::rateUnavailable());
    }

    /**
     * Asks once for everything that needs a confirmation.
     *
     * @throws PersonalChangeRefused
     */
    private function refuseUnlessFinal(PersonalMonthView $view, bool $confirmed): void
    {
        $part = $view->household->state === HouseholdPartState::Amount && ! $view->household->closed ? $this->canStillChange($view->household) : null;
        $refusal = $view->upcoming->isZero() ? $part : PersonalChangeRefused::expenseToCome($part);

        throw_if(! $confirmed && $refusal instanceof PersonalChangeRefused, $refusal);
    }

    private function canStillChange(HouseholdPart $household): PersonalChangeRefused
    {
        return $household->stored ? PersonalChangeRefused::householdMonthOpen() : PersonalChangeRefused::householdMonthNotOpened();
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertAmount(#[SensitiveParameter] ?Money $amount): void
    {
        if ($amount instanceof Money) {
            PersonalLimits::assertAmount($amount);
        }
    }

    /**
     * A blank note is no note, or it would keep a line that nobody typed anything on.
     */
    private function note(#[SensitiveParameter] ?string $note): ?string
    {
        PersonalLimits::assertComment($note);

        return blank($note) ? null : $note;
    }
}
