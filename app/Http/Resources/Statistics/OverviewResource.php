<?php

declare(strict_types=1);

namespace App\Http\Resources\Statistics;

use App\Http\Resources\MoneyResource;
use App\Statistics\MonthRange;
use App\Statistics\MonthSeries;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The closed months of a range with what each cost and what each person who took part carries.
 *
 * @phpstan-import-type Overview from MonthSeries
 *
 * @property array{currency: string, range: MonthRange|null, payer_id: int|null, overview: Overview} $resource
 */
final class OverviewResource extends JsonResource
{
    use FormatsAmounts;

    /**
     * @return array{from: string|null, to: string|null, payer_id: int|null, people: list<array{member_id: int, name: string}>, months: list<array{month: string, total: MoneyResource, from_savings: MoneyResource, shared: MoneyResource, groups: list<array{name: string, total: MoneyResource}>, payer_id: int, members: list<array{member_id: int, role: 'payer'|'share'|'fixed', amount: MoneyResource, calculated: MoneyResource|null, parts_unrounded: MoneyResource|null, overridden: bool, override_reason: string|null}>}>, totals: array{months: list<string>, total: MoneyResource, from_savings: MoneyResource, shared: MoneyResource, members: list<array{member_id: int, amount: MoneyResource, calculated: MoneyResource|null, parts_unrounded: MoneyResource|null, overridden_months: list<string>}>, groups: list<array{name: string, total: MoneyResource}>}}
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
            /** The household's payer today, the member who pays the bills. Each month also names its own. */
            'payer_id' => $this->resource['payer_id'],
            /** Everyone who took part in a month of the range, deactivated members included: today's payer first, then by id. */
            'people' => $overview['people'],
            /** The closed months of the range, the earliest first; a month the household never closed is not here, and no month is made up. */
            'months' => array_map(fn (array $month): array => [
                /** The month as `YYYY-MM`. */
                'month' => $month['month'],
                /** The full cost: the sum of the month's lines, which is also the sum of its groups. */
                'total' => $this->money($month['total'], $currency),
                /** The part of the cost paid from savings, which nobody splits. */
                'from_savings' => $this->money($month['from_savings'], $currency),
                /** What was split, as frozen when the month closed. */
                'shared' => $this->money($month['shared'], $currency),
                /** What each cost group counted, by the group names the lines froze, the largest first. */
                'groups' => array_map(fn (array $group): array => ['name' => $group['name'], 'total' => $this->money($group['total'], $currency)], $month['groups']),
                /** The payer of the month, as it was when the month opened. */
                'payer_id' => $month['payer_id'],
                /** What each person of the month carries, in the order of `people`; a person who took no part in the month is not listed. The amounts add up to `shared`. */
                'members' => array_map(fn (array $member): array => [
                    'member_id' => $member['member_id'],
                    /** `payer` paid the bills of the month, `share` took part in the split of the costs, `fixed` paid a set amount. */
                    'role' => $member['role'],
                    /** What the person carries of the shared amount. For the payer, `shared` less all transfers; for the others their transfer, the one set by hand when `overridden`, else the calculated one. */
                    'amount' => $this->money($member['amount'], $currency),
                    /** The transfer the rules calculated when the month closed, whether or not it was overridden; null for the payer. */
                    'calculated' => $this->optionalMoney($member['calculated'], $currency),
                    /** The sum of the person's frozen line parts, before the transfer was rounded up; it explains `calculated` line by line and is not what anyone paid. Null for the payer. */
                    'parts_unrounded' => $this->optionalMoney($member['parts_unrounded'], $currency),
                    /** Whether the transfer was set by hand instead of calculated. */
                    'overridden' => $member['overridden'],
                    /** Why the transfer was set by hand; null without an override. */
                    'override_reason' => $member['override_reason'],
                ], $month['members']),
            ], $overview['months']),
            /** The same figures added up over the months of the range. `months` lists the month keys they were built from. */
            'totals' => [
                'months' => $totals['months'],
                'total' => $this->money($totals['total'], $currency),
                'from_savings' => $this->money($totals['from_savings'], $currency),
                'shared' => $this->money($totals['shared'], $currency),
                /** Each of `people` added up, in the same order. The amounts add up to `shared`. */
                'members' => array_map(fn (array $member): array => [
                    'member_id' => $member['member_id'],
                    'amount' => $this->money($member['amount'], $currency),
                    /** The calculated transfers of the months the person transferred in; null when they paid the bills in all of theirs. */
                    'calculated' => $this->optionalMoney($member['calculated'], $currency),
                    'parts_unrounded' => $this->optionalMoney($member['parts_unrounded'], $currency),
                    /** The months whose transfer by this person was set by hand. */
                    'overridden_months' => $member['overridden_months'],
                ], $totals['members']),
                'groups' => array_map(fn (array $group): array => ['name' => $group['name'], 'total' => $this->money($group['total'], $currency)], $totals['groups']),
            ],
        ];
    }
}
