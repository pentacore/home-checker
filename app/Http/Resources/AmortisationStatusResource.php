<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Mortgage\AmortisationStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property AmortisationStatus $resource
 */
final class AmortisationStatusResource extends JsonResource
{
    /**
     * @return array{exempt: bool, valuation: MoneyResource|null, valuation_date: string|null, current_credit: MoneyResource, ltv_percent: string|null, peak_credit: MoneyResource|null, required_percent: string, required_yearly: MoneyResource, planned_yearly: MoneyResource, shortfall_yearly: MoneyResource, crossings: list<array{month: string, threshold: string, new_required_percent: string}>, warnings: list<string>}
     */
    public function toArray(Request $request): array
    {
        $status = $this->resource;

        return [
            /** True when the mortgage is flagged as outside the requirement: no requirement, crossing or warning is shown then. */
            'exempt' => $status->exempt,
            /** The valuation the requirement is measured against: the latest purchase or revaluation on or before today (an estimate never counts). Null when there is none. */
            'valuation' => $status->valuation === null ? null : MoneyResource::make($status->valuation),
            /** The day of that valuation, `Y-m-d`; null when there is none. */
            'valuation_date' => $status->valuationDate?->toDateString(),
            /** The total balance of the baseline at the start of the current month. */
            'current_credit' => MoneyResource::make($status->currentCredit),
            /** The loan to value now (current credit over the valuation) as a percent string with two decimals, rounded up; null without a valuation. */
            'ltv_percent' => $status->ltvPercent,
            /** The highest total balance at the start of any month from the month of the valuation to now, which the yearly amount is a percent of; null without a valuation. */
            'peak_credit' => $status->peakCredit === null ? null : MoneyResource::make($status->peakCredit),
            /** The percent of the peak credit required a year in the band of the loan to value now, under the rules in force today; `"0.00"` when nothing is required. */
            'required_percent' => $status->requiredPercent,
            /** The amount to amortise a year: the peak credit x the required percent, rounded half up to a whole minor unit. A fixed amount, it does not shrink with the balance. */
            'required_yearly' => MoneyResource::make($status->requiredYearly),
            /** What the baseline plans to amortise in the twelve months from the current month, lump sums included. */
            'planned_yearly' => MoneyResource::make($status->plannedYearly),
            /** The required amount less the planned one, never below zero. */
            'shortfall_yearly' => MoneyResource::make($status->shortfallYearly),
            /** The months ahead in which the baseline's credit falls through the edge of a band, against the unchanged valuation above (an assumed or grown value never moves a crossing, and a revaluation is not predicted): the month `YYYY-MM`, the edge passed (`"70.00"`) and the percent the band entered requires (guidance: a lower percent is one the lender can lower the requirement to, not a change that happens by itself). At most 24, soonest first. */
            'crossings' => $status->crossings,
            /** What to look at, as machine keys: `no_valuation` (no purchase or revaluation yet), `no_rule` (no rule is in force today), `no_band` (the rules in force are incomplete: no band covers the loan to value, or none starts at zero; nothing is required then, which is flagged, not a real zero), `below_requirement` (the planned amortisation is below the required), `crossing_ahead` (a band is passed within twelve months) and `valuation_old` (the valuation is five years old, so a revaluation may be allowed: five years after the purchase or the last revaluation that changed the amortisation, earlier only after a considerable change in market value for reasons other than general price trends). */
            'warnings' => $status->warnings,
        ];
    }
}
