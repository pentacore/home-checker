<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * How a debt is paid from a month on. It falls due in `dueFrom` and every interval after it.
 */
final readonly class DebtPlan
{
    public CarbonImmutable $from;

    public CarbonImmutable $dueFrom;

    /**
     * @param  int  $amountMinor  the payment (`Same`), the amortisation (`Straight`), the floor (`Lowest`) or 0 (`Full`)
     * @param  string|null  $percent  of a card's bill, a decimal string; only for `Lowest`
     * @param  PaymentInterval  $interval  a month or a quarter; a card is paid every month
     * @param  int  $purchasesMinor  the new purchases expected on a card each month
     */
    public function __construct(
        CarbonImmutable $from,
        public PaymentWay $way,
        #[SensitiveParameter] public int $amountMinor,
        #[SensitiveParameter] public ?string $percent,
        public PaymentInterval $interval,
        CarbonImmutable $dueFrom,
        #[SensitiveParameter] public int $purchasesMinor,
    ) {
        $this->from = $from->startOfMonth();
        $this->dueFrom = $dueFrom->startOfMonth();
    }

    /**
     * The plans with this one, which replaces one from the same month, and with `$dropLater` every later one too.
     *
     * @param  list<self>  $plans
     * @return list<self>
     */
    public function putInto(#[SensitiveParameter] array $plans, bool $dropLater): array
    {
        $kept = array_filter($plans, fn (self $other): bool => $other->from < $this->from || (! $dropLater && $other->from > $this->from));

        return [...array_values($kept), $this];
    }
}
