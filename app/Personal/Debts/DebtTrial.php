<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A debt with another way of paying from a month on, beside the way it is paid now. Nothing of it is stored. Both are counted
 * from the first month without a payment.
 */
final readonly class DebtTrial
{
    /**
     * @param  bool  $nowInUse  whether it is a card in use as it is paid now, so that its last payment says nothing
     * @param  bool  $triedInUse  the same as it was tried
     * @param  list<CarbonImmutable>  $replaces  the months of the later plans that go when this one is used
     * @param  list<array{id: string, name: string, now: CarbonImmutable|null, tried: CarbonImmutable|null}>  $loans  the month each loan of a collected debt is cleared in, null for never; none for any other debt
     */
    public function __construct(
        #[SensitiveParameter] public string $currency,
        #[SensitiveParameter] public DebtForecast $now,
        #[SensitiveParameter] public DebtForecast $tried,
        public bool $nowInUse,
        public bool $triedInUse,
        public array $replaces,
        #[SensitiveParameter] public array $loans,
    ) {}

    public function countedFrom(): ?CarbonImmutable
    {
        return ($this->now->nextUnpaid() ?? $this->tried->nextUnpaid())?->month;
    }

    /**
     * How many months earlier the last payment is, below zero when it is later; null unless both have one, and when the debt
     * is a card in use with either.
     */
    public function monthsEarlier(): ?int
    {
        [$now, $tried] = [$this->now->payoffMonth(), $this->tried->payoffMonth()];

        return $this->isInUse() || ! $now instanceof CarbonImmutable || ! $tried instanceof CarbonImmutable ? null : ($now->year - $tried->year) * 12 + $now->month - $tried->month;
    }

    /**
     * How much less the interest is, below zero when it is more; null unless both are paid off, and when the debt is a
     * card in use with either.
     */
    public function interestLess(): ?Money
    {
        [$now, $tried] = [$this->now->interest(), $this->tried->interest()];

        return $this->isInUse() || $now === null || $tried === null ? null : Money::of($now - $tried, $this->currency);
    }

    private function isInUse(): bool
    {
        return $this->nowInUse || $this->triedInUse;
    }
}
