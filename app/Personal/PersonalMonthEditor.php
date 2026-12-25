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
use App\Personal\Exceptions\PersonalChangeRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The only way to open a person's month, correct it and close it.
 *
 * Each change is one transaction that first locks the owner's row in `users` and then the month, and goes by the rows as
 * they are stored, never by the model it was given. It writes and locks nothing of the household. Whatever is refused leaves
 * nothing behind: a closed month refuses every change with `MonthIsClosed`, and something that is gone is a
 * `ModelNotFoundException`. Texts and amounts are kept out of messages and traces as in `PaymentEditor`.
 */
final readonly class PersonalMonthEditor
{
    public function __construct(private OpenMonthSync $sync, private CurrencyConverter $converter) {}

    /**
     * Opens the month a date is in, with a line for every payment due. A month that is stored already, perhaps by another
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
            $stored = $current->personalMonths()->where('month', $first->toDateString())->lockForUpdate()->first();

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
     * Closes a month, which freezes its lines, the pay, the household's part and both figures.
     *
     * The household's part and the rates are looked up before anything is locked, since a rate may have to be fetched, and
     * none is fetched after that. The part that is frozen is the one read by this call, which may be another than the person
     * saw when they confirmed. Should it change after it was read, the closed month says so.
     *
     * @param  bool  $confirmed  Whether the person knows that the household's part can still change.
     *
     * @throws PersonalChangeRefused when the household's part or a rate is not known, or when the part can still change and that is not confirmed
     * @throws MonthIsClosed when the month is closed already
     */
    public function close(PersonalMonth $month, bool $confirmed): void
    {
        $before = PersonalMonth::query()->with(['user', 'lines'])->findOrFail($month->id);
        throw_if($before->status === MonthStatus::Closed, MonthIsClosed::for($before->month));

        $household = HouseholdParts::of($before->user, [$before->month])[$before->month->format('Y-m')];
        $rates = new PersonalRates($this->converter);
        // Only for the rates it asks for, which are kept.
        MonthCalculator::for($before->user, $rates)->open($before, $household);
        $rates->seal();

        DB::transaction(function () use ($month, $confirmed, $household, $rates): void {
            $current = $this->lockOpenMonth($month->id);
            $view = MonthCalculator::for($current->user, $rates)->open($current, $household);

            $this->refuseUnlessKnown($view);
            throw_if(! $confirmed && $household->state === HouseholdPartState::Amount && ! $household->closed, $this->canStillChange($household));

            foreach ($view->lines as $position => $line) {
                $current->lines[$position]->update(['base_minor' => $line->base?->minor, 'rate' => $line->rate, 'rate_date' => $line->rateDate]);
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
            ]);
        });
    }

    /**
     * Opens a closed month again: what it froze is dropped, and its lines catch up with the payments.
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
                ...array_fill_keys(['closed_at', 'pay_minor', 'pay_source', 'household_state', 'household_minor', 'household_incomplete', 'left_minor', 'spread_minor'], null),
            ]);
            $current->lines()->update(['base_minor' => null, 'rate' => null, 'rate_date' => null]);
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
     * payment again, and goes if the payment is not due that month any more and there is no note.
     *
     * @throws PersonalChangeRefused when the amount is neither in the currency of the line nor in the household's
     */
    public function setLine(PersonalMonthLine $line, #[SensitiveParameter] ?Money $actual, #[SensitiveParameter] ?string $note): void
    {
        $note = $this->note($note);
        $this->assertAmount($actual);

        DB::transaction(function () use ($line, $actual, $note): void {
            $month = $this->lockMonthOf($line);
            $current = $month->lines()->findOrFail($line->id);
            throw_if($actual instanceof Money && ! in_array($actual->currency, [$current->currency, $month->base_currency], true), PersonalChangeRefused::wrongCurrency());

            $current->update(['actual' => $actual, 'note' => $note]);

            if ($current->personal_payment_id !== null) {
                $this->sync->month($month);
            }
        });
    }

    /**
     * Changes what is given of the actual amount and the note of a line as `setLine()` does, and leaves the other as it is
     * stored: what another request typed in the meantime is not put back.
     *
     * @param  array{actual?: Money|null, note?: string|null}  $changes
     *
     * @throws PersonalChangeRefused when the amount is neither in the currency of the line nor in the household's
     */
    public function changeLine(PersonalMonthLine $line, #[SensitiveParameter] array $changes): void
    {
        DB::transaction(function () use ($line, $changes): void {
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
     */
    public function addLine(PersonalMonth $month, #[SensitiveParameter] string $name, PaymentDirection $direction, #[SensitiveParameter] Money $amount, #[SensitiveParameter] ?string $note): PersonalMonthLine
    {
        PersonalLimits::assertTexts($name, null);
        $note = $this->note($note);
        $this->assertAmount($amount);

        return DB::transaction(function () use ($month, $name, $direction, $amount, $note): PersonalMonthLine {
            $current = $this->lockOpenMonth($month->id);

            return $current->lines()->create([
                'name' => $name,
                'direction' => $direction,
                'interval' => PaymentInterval::Once,
                'planned' => $amount,
                'note' => $note,
                'sort_order' => $current->nextSortOrder(),
            ]);
        });
    }

    /**
     * Removes a line that was added to the month by itself, or one that does not count: its payment is not due that month any
     * more, and nothing was paid.
     *
     * @throws PersonalChangeRefused when the line is that of a payment and counts
     */
    public function removeLine(PersonalMonthLine $line): void
    {
        DB::transaction(function () use ($line): void {
            $current = $this->lockMonthOf($line)->lines()->findOrFail($line->id);
            throw_if($current->personal_payment_id !== null && $current->counts(), PersonalChangeRefused::lineOfPayment());

            $current->delete();
        });
    }

    /**
     * The month as it is stored now, locked after its owner.
     */
    private function lockMonth(int $id): PersonalMonth
    {
        $owner = OwnerLock::acquire(User::query()->whereHas('personalMonths', fn (Builder $months): Builder => $months->whereKey($id)));

        return $owner->personalMonths()->lockForUpdate()->findOrFail($id);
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
