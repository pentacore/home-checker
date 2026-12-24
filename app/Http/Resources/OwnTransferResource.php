<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Households\OwnTransfers;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the caller transfers for a month. The total only: a part of a cost would reveal the cost.
 *
 * @phpstan-import-type OwnTransfer from OwnTransfers
 *
 * @property OwnTransfer $resource
 */
final class OwnTransferResource extends JsonResource
{
    /**
     * @return array{month: string, status: 'planned'|'open'|'closed', payer_name: string, amount: MoneyResource|null, received_at: string|null}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The month as `YYYY-MM`. */
            'month' => MonthKey::format($this->resource['month']),
            /** `planned` while the month is not opened, `open` while its amounts can still change, `closed` when it is settled. */
            'status' => $this->resource['status']->value,
            /** Who the amount goes to: the one who pays the bills of that month. */
            'payer_name' => $this->resource['payer'],
            /** What the caller transfers for the month; null while the month is not ready to be worked out. */
            'amount' => $this->resource['amount'] instanceof Money ? MoneyResource::make($this->resource['amount']) : null,
            /** When the transfer was marked as received, ISO 8601; null until then. */
            'received_at' => $this->resource['receivedAt']?->toIso8601String(),
        ];
    }
}
