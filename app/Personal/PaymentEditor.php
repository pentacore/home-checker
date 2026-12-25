<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Exceptions\PersonalChangeRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * The only way to change a person's payments, their prices and the person's own pay after tax.
 *
 * Each change is one transaction that first locks the owner's row in `users`, and then goes by the rows as they are stored,
 * never by the model it was given. The lines of the open months follow in the same transaction (`OpenMonthSync`). It writes
 * and locks nothing of the household. Whatever is refused leaves nothing behind.
 *
 * A name, comment, amount or month the tables are not for is the caller's mistake, stopped here and not by the database,
 * whose errors repeat the row in the logs. Every text and amount in a signature is a `SensitiveParameter`, so that the stack
 * trace of a failure does not log it either.
 */
final readonly class PaymentEditor
{
    public function __construct(private OpenMonthSync $sync) {}

    /**
     * Adds a payment, due for the first time in the month its first price starts.
     *
     * @throws PersonalChangeRefused when money in would be shared, the last month is before the first, or the category cannot be chosen
     */
    public function create(User $owner, #[SensitiveParameter] string $name, PaymentDirection $direction, #[SensitiveParameter] PaymentPrice $first, #[SensitiveParameter] ?string $comment, bool $shared, ?CarbonImmutable $lastMonth, #[SensitiveParameter] ?int $categoryId = null): PersonalPayment
    {
        $lastMonth = $lastMonth?->startOfMonth();
        PersonalLimits::assertTexts($name, $comment);
        $this->assertPrice($first);
        $this->assertLastMonth($lastMonth);

        return DB::transaction(function () use ($owner, $name, $direction, $first, $comment, $shared, $lastMonth, $categoryId): PersonalPayment {
            $current = OwnerLock::acquire(User::query()->whereKey($owner->id));
            $this->refuseUnlessFits($direction, $shared, $first->from, $lastMonth);
            PersonalCategory::refuseUnlessUsable($current, $categoryId);

            $payment = $current->personalPayments()->create([
                'name' => $name,
                'direction' => $direction,
                'comment' => $comment,
                'shared' => $shared,
                'last_month' => $lastMonth?->toDateString(),
                'category_id' => $categoryId,
            ]);
            $this->putPrice($payment, $first);
            $this->sync->payment($payment);

            return $payment;
        });
    }

    /**
     * Changes everything of a payment but its prices, its category and its direction, which stays what it was. Prices that start after a
     * new last month are kept, and apply again if the last month is moved past them.
     *
     * @throws PersonalChangeRefused when money in would be shared, or the last month is before the first
     * @throws ModelNotFoundException when the payment is gone by now
     */
    public function update(PersonalPayment $payment, #[SensitiveParameter] string $name, #[SensitiveParameter] ?string $comment, bool $shared, ?CarbonImmutable $lastMonth): void
    {
        $lastMonth = $lastMonth?->startOfMonth();
        PersonalLimits::assertTexts($name, $comment);
        $this->assertLastMonth($lastMonth);

        DB::transaction(function () use ($payment, $name, $comment, $shared, $lastMonth): void {
            $current = $this->lockPayment($payment->id);
            $this->refuseUnlessFits($current->direction, $shared, $this->firstPrice($current)->valid_from, $lastMonth);

            $current->update([
                'name' => $name,
                'comment' => $comment,
                'shared' => $shared,
                'last_month' => $lastMonth?->toDateString(),
            ]);
            $this->sync->payment($current);
        });
    }

    /**
     * Changes the given fields of a payment as `update()` does, and leaves the others as they are stored: what another request
     * changed in the meantime is not put back.
     *
     * @param  array{name?: string, comment?: string|null, shared?: bool, last_month?: CarbonImmutable|null, category_id?: int|null}  $changes
     *
     * @throws PersonalChangeRefused when money in would be shared, the last month is before the first, or the category cannot be chosen
     * @throws ModelNotFoundException when the payment is gone by now
     */
    public function change(PersonalPayment $payment, #[SensitiveParameter] array $changes): void
    {
        DB::transaction(function () use ($payment, $changes): void {
            $current = $this->lockPayment($payment->id);

            if (array_key_exists('category_id', $changes)) {
                PersonalCategory::refuseUnlessUsable($current->user, $changes['category_id'], $current->category_id);
                $current->update(['category_id' => $changes['category_id']]);
            }

            $this->update(
                $current,
                $changes['name'] ?? $current->name,
                array_key_exists('comment', $changes) ? $changes['comment'] : $current->comment,
                $changes['shared'] ?? $current->shared,
                array_key_exists('last_month', $changes) ? $changes['last_month'] : $current->last_month,
            );
        });
    }

    /**
     * Sets what a payment costs and how often it is paid from a month on, in place of a price that starts in the same month.
     *
     * @throws PersonalChangeRefused when the month is outside the payment, a price would follow one that is paid once, or that one is in a closed month
     * @throws ModelNotFoundException when the payment is gone by now
     */
    public function setPrice(PersonalPayment $payment, #[SensitiveParameter] PaymentPrice $price): PersonalPaymentPrice
    {
        $this->assertPrice($price);

        return DB::transaction(function () use ($payment, $price): PersonalPaymentPrice {
            $current = $this->lockPayment($payment->id);
            $outside = $price->from < $this->firstPrice($current)->valid_from
                || ($current->last_month instanceof CarbonImmutable && $price->from > $current->last_month);

            throw_if($outside, PersonalChangeRefused::outsidePayment());

            $month = $price->from->toDateString();
            $followsOnce = $current->prices()->where('valid_from', '<', $month)->where('interval', PaymentInterval::Once)->exists();
            $isFollowed = $price->interval === PaymentInterval::Once && $current->prices()->where('valid_from', '>', $month)->exists();

            throw_if($followsOnce || $isFollowed, PersonalChangeRefused::onceHasNoLaterPrice());
            throw_if($this->isPaidOnceInClosedMonth($current, $price->from), PersonalChangeRefused::onceInClosedMonth());

            $stored = $this->putPrice($current, $price);
            $this->sync->payment($current);

            return $stored;
        });
    }

    /**
     * Deletes a price, so that the one before it applies from its month on.
     *
     * @throws PersonalChangeRefused when it is the first price of the payment
     * @throws ModelNotFoundException when the price is gone by now
     */
    public function removePrice(PersonalPaymentPrice $price): void
    {
        DB::transaction(function () use ($price): void {
            OwnerLock::acquire(User::query()->whereHas('personalPayments.prices', fn (Builder $prices): Builder => $prices->whereKey($price->id)));

            $current = PersonalPaymentPrice::query()->with('payment')->findOrFail($price->id);
            throw_if($this->firstPrice($current->payment)->is($current), PersonalChangeRefused::onlyPrice());

            $current->delete();
            $this->sync->payment($current->payment);
        });
    }

    /**
     * Deletes a payment entered by mistake, with its prices and its lines in the open months.
     *
     * @throws PersonalChangeRefused when a line of it is in a closed month, or has an actual amount or a note
     * @throws ModelNotFoundException when the payment is gone by now
     */
    public function delete(PersonalPayment $payment): void
    {
        DB::transaction(function () use ($payment): void {
            $current = $this->lockPayment($payment->id);
            $this->sync->remove($current);
            $current->delete();
        });
    }

    /**
     * Ends a payment the month before a debt of the same person takes over from it, or deletes it when it starts no earlier
     * than that. What was typed on its lines from then on goes on as the debt's (`OpenMonthSync::handOver()`). Call it when the
     * debt is made, in the same transaction.
     *
     * What was paid before is still spread over the months its interval covers, as with any payment that ends.
     *
     * @throws PersonalChangeRefused when it is money in or in another currency, or a line of it from then on is in a closed month or was paid in another currency
     * @throws ModelNotFoundException when the payment is gone by now, or is that of someone else
     */
    public function replace(PersonalPayment $payment, PersonalDebt $debt, CarbonImmutable $from): void
    {
        DB::transaction(function () use ($payment, $debt, $from): void {
            $owner = OwnerLock::acquire(User::query()->whereKey($debt->user_id));
            $current = $owner->personalPayments()->with('prices')->findOrFail($payment->id);
            $before = $current->prices->last(fn (PersonalPaymentPrice $price): bool => $price->valid_from <= $from);
            $applies = $current->prices->filter(fn (PersonalPaymentPrice $price): bool => $price->valid_from > $from || $price === $before);

            throw_if($current->direction !== PaymentDirection::Out || $applies->contains(fn (PersonalPaymentPrice $price): bool => $price->currency !== $debt->currency), PersonalChangeRefused::paymentCannotBeReplaced());

            $this->sync->handOver($current, $debt, $from);

            if ($current->prices->firstOrFail()->valid_from >= $from) {
                $current->delete();
            } elseif (! $current->last_month instanceof CarbonImmutable || $current->last_month >= $from) {
                $current->update(['last_month' => $from->subMonth()->toDateString()]);
            }
        });
    }

    /**
     * Sets what a person is paid after tax from a month on, in place of the pay that starts in the same month.
     *
     * @throws CurrencyMismatch when the amount is not in the household's currency
     * @throws ModelNotFoundException when the person belongs to no household
     */
    public function setPay(User $owner, #[SensitiveParameter] Money $amount, CarbonImmutable $from): PersonalPay
    {
        $from = $from->startOfMonth();
        PersonalLimits::assertAmount($amount);
        PersonalLimits::assertMonth($from);

        return DB::transaction(function () use ($owner, $amount, $from): PersonalPay {
            $current = OwnerLock::acquire(User::query()->whereKey($owner->id));
            $currency = $current->householdOrFail()->base_currency;
            throw_if($amount->currency !== $currency, CurrencyMismatch::between($currency, $amount->currency));

            return $current->personalPays()->updateOrCreate(['valid_from' => $from->toDateString()], ['amount' => $amount]);
        });
    }

    /**
     * Deletes a pay, so that the one before it applies from its month on.
     *
     * @throws ModelNotFoundException when the pay is gone by now
     */
    public function removePay(PersonalPay $pay): void
    {
        DB::transaction(function () use ($pay): void {
            $owner = OwnerLock::acquire(User::query()->whereHas('personalPays', fn (Builder $pays): Builder => $pays->whereKey($pay->id)));

            $owner->personalPays()->findOrFail($pay->id)->delete();
        });
    }

    /**
     * The payment as it is stored, read under the lock on its owner.
     */
    private function lockPayment(string $id): PersonalPayment
    {
        $owner = OwnerLock::acquire(User::query()->whereHas('personalPayments', fn (Builder $payments): Builder => $payments->whereKey($id)));

        return $owner->personalPayments()->findOrFail($id);
    }

    /**
     * The price a payment starts with, which it always has.
     */
    private function firstPrice(PersonalPayment $payment): PersonalPaymentPrice
    {
        return $payment->prices()->firstOrFail();
    }

    /**
     * Whether what is paid once in a month is in that month and it is closed: a new amount would count nowhere.
     */
    private function isPaidOnceInClosedMonth(PersonalPayment $payment, CarbonImmutable $month): bool
    {
        return $payment->prices()->where('valid_from', $month->toDateString())->where('interval', PaymentInterval::Once)->exists()
            && PersonalMonthLine::query()->where('personal_payment_id', $payment->id)
                ->whereHas('month', fn (Builder $months): Builder => $months->where('month', $month->toDateString())->where('status', MonthStatus::Closed))
                ->exists();
    }

    private function putPrice(PersonalPayment $payment, #[SensitiveParameter] PaymentPrice $price): PersonalPaymentPrice
    {
        return $payment->prices()->updateOrCreate(
            ['valid_from' => $price->from->toDateString()],
            ['amount' => $price->amount, 'interval' => $price->interval],
        );
    }

    /**
     * @throws PersonalChangeRefused
     */
    private function refuseUnlessFits(PaymentDirection $direction, bool $shared, CarbonImmutable $firstMonth, ?CarbonImmutable $lastMonth): void
    {
        throw_if($shared && $direction === PaymentDirection::In, PersonalChangeRefused::incomeIsNotShared());
        throw_if($lastMonth instanceof CarbonImmutable && $lastMonth < $firstMonth, PersonalChangeRefused::outsidePayment());
    }

    private function assertPrice(#[SensitiveParameter] PaymentPrice $price): void
    {
        PersonalLimits::assertAmount($price->amount);
        PersonalLimits::assertMonth($price->from);
    }

    private function assertLastMonth(?CarbonImmutable $lastMonth): void
    {
        if ($lastMonth instanceof CarbonImmutable) {
            PersonalLimits::assertMonth($lastMonth);
        }
    }
}
