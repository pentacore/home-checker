<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use SensitiveParameter;

/**
 * Keeps the lines of a person's open months in step with their payments and debts. What the person typed is theirs: a line with an
 * actual amount stays as it is, and one with a note is not removed. Either is marked when its payment or debt is not due that
 * month any more (`due`). Closed months are never touched.
 *
 * What is left of a debt after one month decides the next, so a change of it is followed in every open month at once.
 *
 * Call it inside the transaction of the change, with the owner's row locked. It locks the open months in month order.
 */
final readonly class OpenMonthSync
{
    /**
     * After a change of one payment: its line in every open month.
     */
    public function payment(PersonalPayment $payment): void
    {
        $payment->load('prices');

        $months = $this->openMonths($payment->user_id)->with('lines')->get();

        foreach ($months as $month) {
            $this->line($month, $payment, $payment->schedule());
        }
    }

    /**
     * After a change of one debt, or of what is paid on it: its line in every open month.
     */
    public function debt(PersonalDebt $debt): void
    {
        $months = $this->openMonths($debt->user_id)->with('lines')->get();

        if ($months->isNotEmpty()) {
            $this->debtLines($months, DebtForecasts::for($debt->user), [$debt->load('plans')]);
        }
    }

    /**
     * After a month was opened or opened again: a line for every payment and debt due then. What was paid on a debt may be
     * another amount now, so its lines in the other open months follow. The month is open, and all open ones are locked.
     */
    public function month(PersonalMonth $month): void
    {
        $this->payments($month);
        $forecasts = DebtForecasts::for($month->user);

        if ($forecasts->debts() !== []) {
            $this->debtLines($this->openMonths($month->user_id)->with('lines')->get(), $forecasts, $forecasts->debts());
            $month->load('lines');
        }
    }

    /**
     * After something typed on the line of a payment was changed: a line for every payment due in its month. The month is open
     * and locked.
     */
    public function payments(PersonalMonth $month): void
    {
        $month->load('lines');

        foreach ($month->user->personalPayments()->with('prices')->orderBy('id')->get() as $payment) {
            $this->line($month, $payment, $payment->schedule());
        }
    }

    /**
     * Before a payment is deleted: takes its lines away.
     *
     * @throws PersonalChangeRefused when one is in a closed month, or has an actual amount or a note
     */
    public function remove(PersonalPayment $payment): void
    {
        $this->removeLines($payment->user_id, 'personal_payment_id', $payment->id, PersonalChangeRefused::inUse());
    }

    /**
     * Before a debt is deleted: takes its lines away.
     *
     * @throws PersonalChangeRefused when one is in a closed month, or has an actual amount or a note
     */
    public function removeDebt(PersonalDebt $debt): void
    {
        $this->removeLines($debt->user_id, 'personal_debt_id', $debt->id, PersonalChangeRefused::debtInUse());
    }

    /**
     * When a debt takes over a payment from a month on: lines from then on with something typed on them become extra payments
     * of the debt, which are ordinary ones after `debt()` where it is due, and the others go. Nothing of the payment is left
     * in those months.
     *
     * @throws PersonalChangeRefused when one is in a closed month, or has an actual amount in another currency than the debt
     */
    public function handOver(PersonalPayment $payment, PersonalDebt $debt, CarbonImmutable $from): void
    {
        $this->openMonths($payment->user_id)->get();
        $lines = PersonalMonthLine::query()->where('personal_payment_id', $payment->id)
            ->whereRelation('month', 'month', '>=', $from->toDateString())
            ->with('month')
            ->get();

        throw_if($lines->contains(fn (PersonalMonthLine $line): bool => $line->month->status === MonthStatus::Closed
            || ($line->actual_currency !== null && $line->actual_currency !== $debt->currency)), PersonalChangeRefused::paymentCannotBeReplaced());

        foreach ($lines as $line) {
            if ($line->actual_minor === null && $line->note === null) {
                $line->delete();
            } else {
                $line->asExtraPayment($debt)->save();
            }
        }
    }

    /**
     * @param  'personal_payment_id'|'personal_debt_id'  $column
     *
     * @throws PersonalChangeRefused
     */
    private function removeLines(int $userId, #[SensitiveParameter] string $column, string $id, PersonalChangeRefused $refusal): void
    {
        $this->openMonths($userId)->get();
        $lines = PersonalMonthLine::query()->where($column, $id);
        $used = (clone $lines)->where(fn (Builder $line): Builder => $line
            ->whereNotNull('actual_minor')
            ->orWhereNotNull('note')
            ->orWhereRelation('month', 'status', MonthStatus::Closed))->exists();

        throw_if($used, $refusal);

        $lines->delete();
    }

    /**
     * @return Builder<PersonalMonth>
     */
    private function openMonths(int $userId): Builder
    {
        return PersonalMonth::query()->where('user_id', $userId)->where('status', MonthStatus::Open)->orderBy('month')->lockForUpdate();
    }

    /**
     * @param  Collection<int, PersonalMonth>  $months  With their lines.
     * @param  list<PersonalDebt>  $debts  With their plans.
     */
    private function debtLines(Collection $months, DebtForecasts $forecasts, #[SensitiveParameter] array $debts): void
    {
        foreach ($months as $month) {
            foreach ($debts as $debt) {
                $this->debtLine($month, $debt, $forecasts->lineIn($debt, $month->month));
            }
        }
    }

    /**
     * @param  DebtMonth|null  $due  null when the debt makes no line that month
     */
    private function debtLine(PersonalMonth $month, PersonalDebt $debt, #[SensitiveParameter] ?DebtMonth $due): void
    {
        $line = $month->lines->firstWhere('personal_debt_id', $debt->id);

        if (! $line instanceof PersonalMonthLine) {
            if ($due instanceof DebtMonth) {
                $line = PersonalMonthLine::forDebt($debt, $due, $month->nextSortOrder());
                $month->lines()->save($line);
                $month->lines->push($line);
            }

            return;
        }

        if ($line->actual_minor !== null && ! $due instanceof DebtMonth) {
            // Counted in full, as an extra payment.
            $line->update(['due' => false, 'interval' => PaymentInterval::Once]);

            return;
        }

        if ($line->actual_minor !== null && $line->due) {
            return;
        }

        if (! $due instanceof DebtMonth && $line->note === null) {
            $line->delete();

            return;
        }

        $line->followDebt($debt, $due)->save();
    }

    private function line(PersonalMonth $month, PersonalPayment $payment, PaymentSchedule $schedule): void
    {
        $price = $schedule->dueIn($month->month);
        $line = $month->lines->firstWhere('personal_payment_id', $payment->id);

        if (! $line instanceof PersonalMonthLine) {
            if ($price instanceof PaymentPrice) {
                $line = PersonalMonthLine::forPayment($payment, $price, $month->nextSortOrder());
                $month->lines()->save($line);
                $month->lines->push($line);
            }

            return;
        }

        if ($line->actual_minor !== null) {
            $line->update(['due' => $price instanceof PaymentPrice]);

            return;
        }

        if (! $price instanceof PaymentPrice && $line->note === null) {
            $line->delete();

            return;
        }

        $line->follow($payment, $price)->save();
    }
}
