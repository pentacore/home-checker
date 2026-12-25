<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Personal\Exceptions\PersonalChangeRefused;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps the lines of a person's open months in step with their payments. What the person typed is theirs: a line with an
 * actual amount stays as it is, and one with a note is not removed. Either is marked when its payment is not due that month
 * any more (`due`). Closed months are never touched.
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

        $months = $this->openMonths($payment)->with('lines')->get();

        foreach ($months as $month) {
            $this->line($month, $payment, $payment->schedule());
        }
    }

    /**
     * After a month was opened or opened again, or something typed in it was taken away: a line for every payment. The month
     * is open and locked.
     */
    public function month(PersonalMonth $month): void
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
        $this->openMonths($payment)->get();
        $lines = PersonalMonthLine::query()->where('personal_payment_id', $payment->id);

        $used = (clone $lines)->where(fn (Builder $line): Builder => $line
            ->whereNotNull('actual_minor')
            ->orWhereNotNull('note')
            ->orWhereRelation('month', 'status', MonthStatus::Closed))->exists();

        throw_if($used, PersonalChangeRefused::inUse());

        $lines->delete();
    }

    /**
     * @return Builder<PersonalMonth>
     */
    private function openMonths(PersonalPayment $payment): Builder
    {
        return PersonalMonth::query()->where('user_id', $payment->user_id)->where('status', MonthStatus::Open)->orderBy('month')->lockForUpdate();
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
