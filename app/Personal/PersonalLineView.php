<?php

declare(strict_types=1);

namespace App\Personal;

use App\Money\Money;
use App\Personal\Debts\DebtPayable;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * One line of a personal month as it is shown. `id` is null in a month that is not stored. A line has a `paymentId` or a
 * `debtId`, and neither when it was added to the month by itself. `comment` is that of the payment or debt and `note` is
 * about this month only.
 *
 * `due` is false for a line that is kept for what was typed on it, though its payment or debt is not due that month any more,
 * and for an extra payment of a debt. It is in neither figure of the month unless it has an actual amount (`counts()`).
 *
 * `base` is what the line counts in the household's currency: its actual amount, else the planned one. It is null when no
 * exchange rate can be had, and for a line that does not count. `rate` and `rateDate` are only set for an amount that had to
 * be converted.
 *
 * `lastPayment` is the last month the payment falls due, when it has an end. A closed month does not tell it: it was not frozen.
 * A debt's line does not either: that is a forecast.
 *
 * `categoryId` is that of the payment or debt as it is now, or the line's own when it was added to the month by itself.
 *
 * `tellsCategory` is false for someone who may not know that there are any.
 *
 * `debtLeft` is what is owed on the debt after the payment, in its currency; null when that is not known. `asksForBill` says
 * that a card has no balance for the month, so what the line counts may be too little.
 *
 * `debtPayable` is what can be chosen as paid on the debt, and null unless the line is of a debt in an open month. It is only for
 * the owner: `isOwn` is false for anyone else.
 */
final readonly class PersonalLineView
{
    /**
     * @param  list<DebtPayable>|null  $debtPayable
     */
    public function __construct(
        public ?string $id,
        public ?string $paymentId,
        #[SensitiveParameter] public string $name,
        #[SensitiveParameter] public ?string $comment,
        #[SensitiveParameter] public ?string $note,
        public PaymentDirection $direction,
        public PaymentInterval $interval,
        #[SensitiveParameter] public Money $planned,
        #[SensitiveParameter] public ?Money $actual,
        public bool $due,
        #[SensitiveParameter] public ?Money $base,
        #[SensitiveParameter] public ?string $rate,
        public ?CarbonImmutable $rateDate,
        public ?CarbonImmutable $lastPayment,
        #[SensitiveParameter] public ?string $debtId,
        #[SensitiveParameter] public ?Money $debtLeft,
        public bool $asksForBill,
        #[SensitiveParameter] public ?int $categoryId,
        public bool $tellsCategory = true,
        #[SensitiveParameter] public ?array $debtPayable = null,
        public bool $isOwn = true,
    ) {}

    /**
     * The line for someone else than its owner.
     */
    public function forReader(): self
    {
        return clone($this, ['debtPayable' => null, 'isOwn' => false]);
    }

    /**
     * The line for someone who is not told of categories.
     */
    public function withoutCategory(): self
    {
        return clone($this, ['categoryId' => null, 'tellsCategory' => false]);
    }

    /**
     * A line with what it counts in the household's currency, which the line itself only keeps once its month is closed.
     *
     * @param  list<DebtPayable>|null  $debtPayable
     */
    public static function of(PersonalMonthLine $line, #[SensitiveParameter] ?Money $base, #[SensitiveParameter] ?string $rate, ?CarbonImmutable $rateDate, ?CarbonImmutable $lastPayment = null, #[SensitiveParameter] ?Money $debtLeft = null, bool $asksForBill = false, #[SensitiveParameter] ?array $debtPayable = null): self
    {
        return new self(
            id: $line->exists ? $line->id : null,
            paymentId: $line->personal_payment_id,
            name: $line->name,
            comment: $line->payment_comment,
            note: $line->note,
            direction: $line->direction,
            interval: $line->interval,
            planned: $line->planned,
            actual: $line->actual,
            due: $line->due,
            base: $base,
            rate: $rate,
            rateDate: $rateDate,
            lastPayment: $lastPayment,
            debtId: $line->personal_debt_id,
            debtLeft: $debtLeft,
            asksForBill: $asksForBill,
            categoryId: $line->categoryId(),
            debtPayable: $debtPayable,
        );
    }

    /**
     * Whether the line is in the figures of its month: something is due, or was really paid.
     */
    public function counts(): bool
    {
        return $this->due || $this->actual instanceof Money;
    }
}
