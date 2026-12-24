<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\MemberTransfer;
use App\Costs\MonthKey;
use App\Costs\MonthView;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A month: planned (calculated from the rules, not stored), open or closed. A summary by default; `withLines()` adds
 * the lines.
 *
 * The answer names one partner, so it can only show a month with exactly one person besides the payer; any other month is
 * refused here, before a page or an answer is built from it.
 *
 * @property MonthView $resource
 */
final class MonthResource extends JsonResource
{
    private bool $withLines = false;

    /**
     * @throws MonthCannotBePlanned when the month does not have exactly one person besides the payer
     */
    public function __construct(MonthView $resource)
    {
        throw_if(count($resource->split->transfers) !== 1, MonthCannotBePlanned::notTwoMembers());

        parent::__construct($resource);
    }

    /**
     * Include the month's lines.
     */
    public function withLines(): static
    {
        $this->withLines = true;

        return $this;
    }

    /**
     * @return array{month: string, status: 'planned'|'open'|'closed', payer_id: int, partner_id: int, totals: MonthTotalsResource, transfer: array{calculated: MoneyResource, override: MoneyResource|null, override_reason: string|null, effective: MoneyResource, received_at: string|null}, lines?: AnonymousResourceCollection}
     */
    public function toArray(Request $request): array
    {
        $transfer = $this->resource->split->transfers[0];

        return [
            /** The month as `YYYY-MM`. */
            'month' => MonthKey::format($this->resource->month),
            /** `planned` while the month is only calculated from the rules, `open` once its lines are made and amounts are entered, `closed` when it is frozen. */
            'status' => $this->resource->status->value,
            /** The member who pays the bills in this month. */
            'payer_id' => $this->resource->payerId,
            /** The member who transfers a share to the payer in this month. */
            'partner_id' => $transfer->userId,
            'totals' => MonthTotalsResource::make($this->resource->split),
            'transfer' => $this->transfer($transfer),
            /** The month's lines, in the name order of the costs; only when the lines are asked for. */
            'lines' => $this->when($this->withLines, fn () => MonthLineResource::collection($this->resource->lines)),
        ];
    }

    /**
     * What the partner transfers: the calculated amount, a manual override with its reason, and the one that counts.
     *
     * @return array{calculated: MoneyResource, override: MoneyResource|null, override_reason: string|null, effective: MoneyResource, received_at: string|null}
     */
    private function transfer(MemberTransfer $transfer): array
    {
        return [
            /** The sum of the partner's parts rounded up once to the household's step. */
            'calculated' => MoneyResource::make($transfer->calculated),
            /** A transfer set by hand instead of the calculated one; null when there is none. */
            'override' => $transfer->override instanceof Money ? MoneyResource::make($transfer->override) : null,
            /** Why the transfer was set by hand; null without an override. */
            'override_reason' => $transfer->overrideReason,
            /** The transfer that counts: the override when there is one, else the calculated one. */
            'effective' => MoneyResource::make($transfer->effective),
            /** When the partner's transfer was marked as received, ISO 8601; null until then, so always null while planned. */
            'received_at' => $transfer->receivedAt?->toIso8601String(),
        ];
    }
}
