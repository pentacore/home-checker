<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One line of a month as it is shown, whether the month is only planned or stored: what the cost is, what was planned
 * and paid, what it counts in the base currency, and how that splits. A planned line has no id, no actual amount, no
 * occurrence day and nothing from savings.
 *
 * `share` splits it between the payer (`payerId`) and the others who share. `original` is what the line counts in the
 * currency of the cost (the actual amount when there is one, else the planned one) and `base` that in the household's
 * base currency, null while the conversion is pending. `basis` says where the amount comes from: `rule`, `estimate` for
 * a utility estimated from earlier readings, `mortgage` for the payment of the mortgage the item is linked to,
 * `no_data` for a utility with nothing to go on. `invoiceId` and `invoiceName` are the invoice the actual amount was
 * confirmed from, when one was. `actualFromMortgage` says the actual amount is the bank's sum for the month, set from
 * the mortgage's actuals and not typed by a person. `usedMonth` is the first day of the month a utility was used in, null
 * for any other line. `categoryId` is the category the item has today, also in a closed month, or a one-off line's own.
 */
final readonly class MonthLineView
{
    /**
     * @param  'rule'|'estimate'|'no_data'|'mortgage'  $basis
     */
    public function __construct(
        public ?int $id,
        public ?int $itemId,
        public string $name,
        public string $group,
        public LineSource $source,
        public SplitRule $splitRule,
        public Money $planned,
        public ?Money $actual,
        public Money $original,
        public ?Money $base,
        public ?string $rate,
        public ?CarbonImmutable $rateDate,
        public bool $rateOverridden,
        public ?CarbonImmutable $occurredOn,
        public Money $fromSavings,
        public ?string $note,
        public LineSplit $share,
        public string $basis,
        public int $payerId,
        public ?int $invoiceId = null,
        public ?string $invoiceName = null,
        public bool $actualFromMortgage = false,
        public ?CarbonImmutable $usedMonth = null,
        public ?int $categoryId = null,
    ) {}

    public static function fromPlanned(PlannedLine $line, int $payerId): self
    {
        return new self(
            id: null,
            itemId: $line->itemId,
            name: $line->itemName,
            group: $line->groupName,
            source: LineSource::Rule,
            splitRule: $line->splitRule,
            planned: $line->original,
            actual: null,
            original: $line->original,
            base: $line->base,
            rate: $line->rate,
            rateDate: $line->rateDate,
            rateOverridden: false,
            occurredOn: null,
            fromSavings: Money::zero($line->share->shared->currency),
            note: null,
            share: $line->share,
            basis: $line->basis,
            payerId: $payerId,
            usedMonth: $line->usedMonth,
            categoryId: $line->categoryId,
        );
    }
}
