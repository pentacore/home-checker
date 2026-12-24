<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MemberTransfer;
use App\Costs\MonthKey;
use App\Costs\MonthView;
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
     * @return array{month: string, status: 'planned'|'open'|'closed', payer_id: int, totals: MonthTotalsResource, transfers: list<MemberTransferResource>, lines?: AnonymousResourceCollection}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The month as `YYYY-MM`. */
            'month' => MonthKey::format($this->resource->month),
            /** `planned` while the month is only calculated from the rules, `open` once its lines are made and amounts are entered, `closed` when it is frozen. */
            'status' => $this->resource->status->value,
            /** The member who pays the bills in this month. */
            'payer_id' => $this->resource->payerId,
            'totals' => MonthTotalsResource::make($this->resource->split),
            /** What each member besides the payer transfers to them in this month, by member id; empty when the payer carries everything alone. */
            'transfers' => array_map(fn (MemberTransfer $transfer): MemberTransferResource => new MemberTransferResource($transfer), $this->resource->split->transfers),
            /** The month's lines, in the name order of the costs; only when the lines are asked for. */
            'lines' => $this->when($this->withLines, fn () => MonthLineResource::collection($this->resource->lines)),
        ];
    }
}
