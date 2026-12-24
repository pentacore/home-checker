<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\ContributionKind;
use App\Costs\MemberTransfer;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What one person transfers to the payer for a month: the calculated amount, a manual override with its reason, and the
 * one that counts.
 *
 * @property MemberTransfer $resource
 */
final class MemberTransferResource extends JsonResource
{
    /**
     * @return array{member_id: int, kind: 'share'|'fixed', parts: MoneyResource, reduction: MoneyResource, calculated: MoneyResource, override: MoneyResource|null, override_reason: string|null, effective: MoneyResource, received_at: string|null}
     */
    public function toArray(Request $request): array
    {
        $transfer = $this->resource;

        return [
            /** The member who transfers; also one who has left the household since. */
            'member_id' => $transfer->userId,
            /** `share` for a member who takes part in the split of the costs, `fixed` for one who pays a set amount. */
            'kind' => $transfer->kind === ContributionKind::Fixed ? 'fixed' : 'share',
            /** The sum of the member's parts of every line, each rounded half up to the öre; zero for a fixed amount. */
            'parts' => MoneyResource::make($transfer->parts),
            /** What the fixed contributions of others take off the parts; zero for a fixed amount. */
            'reduction' => MoneyResource::make($transfer->reduction),
            /** The transfer by rule: the parts less the reduction, rounded up once to the household's step, or the fixed amount as it is. */
            'calculated' => MoneyResource::make($transfer->calculated),
            /** A transfer set by hand instead of the calculated one; null when there is none. */
            'override' => $transfer->override instanceof Money ? MoneyResource::make($transfer->override) : null,
            /** Why the transfer was set by hand; null without an override. */
            'override_reason' => $transfer->overrideReason,
            /** The transfer that counts: the override when there is one, else the calculated one. */
            'effective' => MoneyResource::make($transfer->effective),
            /** When the transfer was marked as received, ISO 8601; null until then, so always null while planned. */
            'received_at' => $transfer->receivedAt?->toIso8601String(),
        ];
    }
}
