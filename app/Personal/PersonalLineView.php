<?php

declare(strict_types=1);

namespace App\Personal;

use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * One line of a personal month as it is shown. `id` is null in a month that is not stored, and `paymentId` for a line added
 * to the month by itself. `comment` is the payment's own and `note` is about this month only.
 *
 * `due` is false for a line that is kept for what was typed on it, though its payment is not due that month any more. It is
 * in neither figure of the month unless it has an actual amount (`counts()`).
 *
 * `base` is what the line counts in the household's currency: its actual amount, else the planned one. It is null when no
 * exchange rate can be had, and for a line that does not count. `rate` and `rateDate` are only set for an amount that had to
 * be converted.
 *
 * `lastPayment` is the last month the payment falls due, when it has an end. A closed month does not tell it: it was not frozen.
 */
final readonly class PersonalLineView
{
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
    ) {}

    /**
     * A line with what it counts in the household's currency, which the line itself only keeps once its month is closed.
     */
    public static function of(PersonalMonthLine $line, #[SensitiveParameter] ?Money $base, #[SensitiveParameter] ?string $rate, ?CarbonImmutable $rateDate, ?CarbonImmutable $lastPayment = null): self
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
