<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Costs\MonthTotals;
use App\Costs\MonthView;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A month: planned (calculated from the rules, not stored), open or closed. A summary by default; `withLines()` adds
 * the lines.
 *
 * @property MonthView $resource
 */
final class MonthResource extends JsonResource
{
    private bool $withLines = false;

    /**
     * Include the month's lines.
     */
    public function withLines(): static
    {
        $this->withLines = true;

        return $this;
    }

    /**
     * `lines` is a `Resource::collection()`, which Typefinder types `unknown[]` from `@return`; the `@typefinder-return`
     * tag says what it holds. See https://github.com/pentacore/Laravel-Typefinder/issues/276
     *
     * @return array{month: string, status: 'planned'|'open'|'closed', payer_id: int, partner_id: int, totals: MonthTotalsResource, transfer: array{calculated: MoneyResource, override: MoneyResource|null, override_reason: string|null, effective: MoneyResource, received_at: string|null}, lines?: AnonymousResourceCollection}
     *
     * @typefinder-return array{month: string, status: 'planned'|'open'|'closed', payer_id: int, partner_id: int, totals: MonthTotalsResource, transfer: array{calculated: MoneyResource, override: MoneyResource|null, override_reason: string|null, effective: MoneyResource, received_at: string|null}, lines?: list<MonthLineResource>}
     */
    public function toArray(Request $request): array
    {
        $totals = $this->resource->totals;

        return [
            /** The month as `YYYY-MM`. */
            'month' => MonthKey::format($this->resource->month),
            /** `planned` while the month is only calculated from the rules, `open` once its lines are made and amounts are entered, `closed` when it is frozen. */
            'status' => $this->resource->status->value,
            /** The member who pays the bills in this month. */
            'payer_id' => $this->resource->payerId,
            /** The member who transfers a share to the payer in this month. */
            'partner_id' => $this->resource->partnerId,
            'totals' => MonthTotalsResource::make($totals),
            'transfer' => $this->transfer($totals, $this->resource->transferReceivedAt),
            /** The month's lines, in the name order of the costs; only when the lines are asked for. */
            'lines' => $this->when($this->withLines, fn () => MonthLineResource::collection($this->resource->lines)),
        ];
    }

    /**
     * What the partner transfers: the calculated amount, a manual override with its reason, and the one that counts.
     *
     * @return array{calculated: MoneyResource, override: MoneyResource|null, override_reason: string|null, effective: MoneyResource, received_at: string|null}
     */
    private function transfer(MonthTotals $totals, ?CarbonImmutable $receivedAt): array
    {
        return [
            /** The sum of the partner's parts rounded up once to the household's step. */
            'calculated' => MoneyResource::make($totals->calculatedTransfer),
            /** A transfer set by hand instead of the calculated one; null when there is none. */
            'override' => $totals->override instanceof Money ? MoneyResource::make($totals->override) : null,
            /** Why the transfer was set by hand; null without an override. */
            'override_reason' => $totals->overrideReason,
            /** The transfer that counts: the override when there is one, else the calculated one. */
            'effective' => MoneyResource::make($totals->transfer),
            /** When the partner's transfer was marked as received, ISO 8601; null until then, so always null while planned. */
            'received_at' => $receivedAt?->toIso8601String(),
        ];
    }
}
