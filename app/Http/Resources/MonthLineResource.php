<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthLineView;
use App\Costs\SplitRule;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of a month, planned or stored. A line of a month that is only planned has no id, no actual amount, no
 * occurrence day and nothing from savings.
 *
 * @property MonthLineView $resource
 */
final class MonthLineResource extends JsonResource
{
    /**
     * @return array{id: int|null, item_id: int|null, name: string, group: string, source: 'rule'|'manual'|'sheet'|'import', split_rule: SplitRule, planned: MoneyResource, actual: MoneyResource|null, original: MoneyResource, base: MoneyResource|null, rate: string|null, rate_date: string|null, rate_overridden: bool, occurred_on: string|null, from_savings: MoneyResource, note: string|null, shared: MoneyResource, shares: list<array{member_id: int, part: MoneyResource}>, basis: 'rule'|'estimate'|'no_data'|'mortgage', invoice: array{id: int, original_name: string|null}|null, actual_from_mortgage: bool, used_month: string|null, category_id: int|null}
     */
    public function toArray(Request $request): array
    {
        $line = $this->resource;

        return [
            /** The stored line; null for a line of a month that is only planned. */
            'id' => $line->id,
            /** The recurring cost the line comes from; null for a one-off line. */
            'item_id' => $line->itemId,
            /** The name of the cost, as it was when the line was made. */
            'name' => $line->name,
            /** The name of the group the cost is listed under, as it was when the line was made. */
            'group' => $line->group,
            /** Where the line comes from: `rule` for a line the cost rules make, `manual` for a one-off line, `sheet` for the import of the sheet, `import` for an imported invoice. */
            'source' => $line->source->value,
            /** How the line is split: `income_share` by the members' incomes, `equal` the same for everyone who shares. */
            'split_rule' => $line->splitRule,
            /** The amount the rules or the estimate give, in the currency of the cost. */
            'planned' => MoneyResource::make($line->planned),
            /** The amount that was paid, in the currency of the cost; null until one is entered, so always null while planned. */
            'actual' => $line->actual === null ? null : MoneyResource::make($line->actual),
            /** The amount the line counts, in the currency of the cost: the actual amount when there is one, else the planned one. */
            'original' => MoneyResource::make($line->original),
            /** The amount in the base currency; null while it cannot be converted yet. */
            'base' => $line->base === null ? null : MoneyResource::make($line->base),
            /** Units of the base currency per unit of the cost's currency; null when the cost is in the base currency. */
            'rate' => $line->rate,
            /** The day the rate belongs to, `Y-m-d`; null when there is no rate. */
            'rate_date' => $line->rateDate?->toDateString(),
            /** Whether the rate was set by hand. A planned line is always converted at the day's rate. */
            'rate_overridden' => $line->rateOverridden,
            /** The day the cost was incurred, `Y-m-d`; null for a planned line. */
            'occurred_on' => $line->occurredOn?->toDateString(),
            /** The part of the cost paid from savings, in the base currency. */
            'from_savings' => MoneyResource::make($line->fromSavings),
            /** A note on the line; null when there is none. */
            'note' => $line->note,
            /** What is split: the base amount less the part from savings. */
            'shared' => MoneyResource::make($line->share->shared),
            /** The shared amount by member, for everyone who takes part in the split: the payer first, with what is left of it, then the others by id, each part rounded half up to the öre. A member who pays a fixed amount has no part. */
            'shares' => [
                ['member_id' => $line->payerId, 'part' => MoneyResource::make($line->share->payerPart)],
                ...array_map(
                    fn (int $memberId, Money $part): array => ['member_id' => $memberId, 'part' => MoneyResource::make($part)],
                    array_keys($line->share->parts),
                    $line->share->parts,
                ),
            ],
            /** Where the amount comes from: `rule` (the cost's version, the month's reading or an amount that was paid), `estimate` (a utility estimated from earlier readings), `mortgage` (the payment the mortgage's baseline projection has for the month, for the cost linked to the mortgage) or `no_data` (a utility with nothing to go on, counted as zero). */
            'basis' => $line->basis,
            /** The invoice import the actual amount was confirmed from (`id` is that of `invoice-imports/{id}`, `original_name` the name its PDF was uploaded under); null when no invoice was put on the line, or its import is gone. */
            'invoice' => $line->invoiceId === null ? null : ['id' => $line->invoiceId, 'original_name' => $line->invoiceName],
            /** Whether the actual amount is the sum of the bank's figures for the month, set from the mortgage's actuals and not typed by a person. Such a line follows the bank's figures when they are corrected; any other write of the actual (a person, an invoice, a reading) clears the mark. Always false for a line that is only planned. */
            'actual_from_mortgage' => $line->actualFromMortgage,
            /** The first day of the month a utility was used in, `Y-m-d`: the month before this one when the cost is paid the month after it is used, else this month. Null for a line that is not of a utility. */
            'used_month' => $line->usedMonth?->toDateString(),
            /** The category the line goes to: the one its recurring cost has today, also in a closed month, or a one-off line's own; null when it has none. It may be one that is removed. */
            'category_id' => $line->categoryId,
        ];
    }
}
