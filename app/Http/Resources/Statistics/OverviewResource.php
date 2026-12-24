<?php

declare(strict_types=1);

namespace App\Http\Resources\Statistics;

use App\Http\Resources\MoneyResource;
use App\Statistics\MonthRange;
use App\Statistics\MonthSeries;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The closed months of a range with what each cost and what each of the two people carries.
 *
 * @phpstan-import-type Overview from MonthSeries
 *
 * @property array{currency: string, range: MonthRange|null, payer_id: int|null, partner_id: int|null, overview: Overview} $resource
 */
final class OverviewResource extends JsonResource
{
    use FormatsAmounts;

    /**
     * @return array{from: string|null, to: string|null, payer_id: int|null, partner_id: int|null, months: list<array{month: string, total: MoneyResource, from_savings: MoneyResource, shared: MoneyResource, groups: list<array{name: string, total: MoneyResource}>, payer_id: int, partner_id: int|null, payer_part: MoneyResource, partner_part: MoneyResource, transfer: MoneyResource, transfer_calculated: MoneyResource, partner_parts_unrounded: MoneyResource, transfer_overridden: bool, transfer_override_reason: string|null}>, totals: array{months: list<string>, total: MoneyResource, from_savings: MoneyResource, shared: MoneyResource, payer_part: MoneyResource, partner_part: MoneyResource, transfer: MoneyResource, transfer_calculated: MoneyResource, partner_parts_unrounded: MoneyResource, transfer_overridden_months: list<string>, groups: list<array{name: string, total: MoneyResource}>}}
     */
    public function toArray(Request $request): array
    {
        $currency = $this->resource['currency'];
        $range = $this->resource['range'];
        $overview = $this->resource['overview'];
        $totals = $overview['totals'];

        return [
            /** The first month of the range actually read, `YYYY-MM`; null when the household has no closed month. */
            'from' => $range?->fromKey(),
            /** The last month of the range actually read, `YYYY-MM`; null when the household has no closed month. */
            'to' => $range?->toKey(),
            /** The household's payer today, the member who pays the bills. Each month also names the two it was split between. */
            'payer_id' => $this->resource['payer_id'],
            /** The household's partner today, the other of its two members; null unless the household has exactly two members and a payer. */
            'partner_id' => $this->resource['partner_id'],
            /** The closed months of the range, the earliest first; a month the household never closed is not here, and no month is made up. */
            'months' => array_map(fn (array $month): array => [
                /** The month as `YYYY-MM`. */
                'month' => $month['month'],
                /** The full cost: the sum of the month's lines, which is also the sum of its groups. */
                'total' => $this->money($month['total'], $currency),
                /** The part of the cost paid from savings, which nobody splits. */
                'from_savings' => $this->money($month['from_savings'], $currency),
                /** What was split between the two, as frozen when the month closed. */
                'shared' => $this->money($month['shared'], $currency),
                /** What each cost group counted, by the group names the lines froze, the largest first. */
                'groups' => array_map(fn (array $group): array => ['name' => $group['name'], 'total' => $this->money($group['total'], $currency)], $month['groups']),
                /** The payer of the month, as it was when the month opened. */
                'payer_id' => $month['payer_id'],
                /** The partner of the month, as it was when the month opened; null when the month does not have exactly one person besides the payer. */
                'partner_id' => $month['member_id'],
                /** What the payer carries of the shared amount: `shared` less the transfer, the month page's "The payer pays". `payer_part` + `partner_part` = `shared`, always. */
                'payer_part' => $this->money($month['payer_part'], $currency),
                /** What the partner carries: the transfer, the one set by hand when `transfer_overridden`, else the calculated one. The same figure as `transfer`. */
                'partner_part' => $this->money($month['transfer'], $currency),
                /** The partner's transfer, as the month page shows it (the override when set). */
                'transfer' => $this->money($month['transfer'], $currency),
                /** The transfer the rules calculated when the month closed (the partner's parts rounded up once to the household's step), whether or not it was overridden. */
                'transfer_calculated' => $this->money($month['calculated'], $currency),
                /** The sum of the lines' frozen partner parts, before the transfer was rounded up; it explains `transfer_calculated` line by line and is not what anyone paid. */
                'partner_parts_unrounded' => $this->money($month['parts_unrounded'], $currency),
                /** Whether `transfer` was set by hand instead of calculated. */
                'transfer_overridden' => $month['overridden'],
                /** Why the transfer was set by hand; null without an override. */
                'transfer_override_reason' => $month['override_reason'],
            ], $overview['months']),
            /** The same figures added up over the months of the range. `months` lists the month keys they were built from. */
            'totals' => [
                'months' => $totals['months'],
                'total' => $this->money($totals['total'], $currency),
                'from_savings' => $this->money($totals['from_savings'], $currency),
                'shared' => $this->money($totals['shared'], $currency),
                'payer_part' => $this->money($totals['payer_part'], $currency),
                'partner_part' => $this->money($totals['transfer'], $currency),
                'transfer' => $this->money($totals['transfer'], $currency),
                'transfer_calculated' => $this->money($totals['calculated'], $currency),
                'partner_parts_unrounded' => $this->money($totals['parts_unrounded'], $currency),
                /** The months whose transfer was set by hand. */
                'transfer_overridden_months' => $totals['overridden_months'],
                'groups' => array_map(fn (array $group): array => ['name' => $group['name'], 'total' => $this->money($group['total'], $currency)], $totals['groups']),
            ],
        ];
    }
}
