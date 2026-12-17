<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\PlannedLine;
use App\Costs\SplitRule;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of a month. A planned line has no id, no actual amount and nothing from savings.
 *
 * @property PlannedLine $resource
 */
final class MonthLineResource extends JsonResource
{
    /**
     * @return array{id: int|null, item_id: int|null, name: string, group: string, source: string, split_rule: SplitRule, planned: MoneyResource, actual: MoneyResource|null, original: MoneyResource, base: MoneyResource|null, rate: string|null, rate_date: string|null, rate_overridden: bool, occurred_on: string|null, from_savings: MoneyResource, note: string|null, shared: MoneyResource, partner_part: MoneyResource, payer_part: MoneyResource, basis: 'rule'|'estimate'|'no_data'}
     */
    public function toArray(Request $request): array
    {
        $line = $this->resource;

        return [
            /** The stored line; null for a line of a month that is only planned. */
            'id' => null,
            /** The recurring cost the line comes from; null for a one-off line. */
            'item_id' => $line->itemId,
            /** The name of the cost. */
            'name' => $line->itemName,
            /** The name of the group the cost is listed under. */
            'group' => $line->groupName,
            /** Where the line comes from: `rule` for a line the cost rules make. */
            'source' => 'rule',
            /** How the line is split: `income_share` by the members' incomes, `equal` half each. */
            'split_rule' => $line->splitRule,
            /** The amount the rules or the estimate give, in the currency of the cost. */
            'planned' => MoneyResource::make($line->original),
            /** The amount that was paid, in the currency of the cost; null until one is entered, so always null while planned. */
            'actual' => null,
            /** The amount the line counts, in the currency of the cost. */
            'original' => MoneyResource::make($line->original),
            /** The amount in the base currency; null while it cannot be converted yet. */
            'base' => $line->base === null ? null : MoneyResource::make($line->base),
            /** Units of the base currency per unit of the cost's currency; null when the cost is in the base currency. */
            'rate' => $line->rate,
            /** The day the rate belongs to, `Y-m-d`; null when there is no rate. */
            'rate_date' => $line->rateDate?->toDateString(),
            /** Whether the rate was set by hand. A planned line is always converted at the day's rate. */
            'rate_overridden' => false,
            /** The day the cost was incurred, `Y-m-d`; null for a planned line. */
            'occurred_on' => null,
            /** The part of the cost paid from savings, in the base currency. */
            'from_savings' => MoneyResource::make(Money::zero($line->share->shared->currency)),
            /** A note on the line; null for a planned line. */
            'note' => null,
            /** What is split: the base amount less the part from savings. */
            'shared' => MoneyResource::make($line->share->shared),
            /** The partner's part of the shared amount, rounded half up to the öre. */
            'partner_part' => MoneyResource::make($line->share->partnerPart),
            /** The payer's part: what is left of the shared amount. */
            'payer_part' => MoneyResource::make($line->share->payerPart),
            /** Where the amount comes from: `rule` (the cost's version or the month's reading), `estimate` (a utility estimated from earlier readings) or `no_data` (a utility with nothing to go on, counted as zero). */
            'basis' => $line->basis,
        ];
    }
}
