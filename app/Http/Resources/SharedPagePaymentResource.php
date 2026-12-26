<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PersonalPaymentView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment or an extra income as someone sees it whom the owner shares the whole page with: all the owner sees, but not
 * whether it is shown to others, which would tell what the owner shares with them.
 *
 * @property PersonalPaymentView $resource
 */
final class SharedPagePaymentResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, direction: PaymentDirection, comment: string|null, amount: MoneyResource, interval: PaymentInterval, next_month: string|null, last_month: string|null, last_payment: string|null, prices: list<array{id: string, from: string, amount: MoneyResource, interval: PaymentInterval}>, category_id?: int|null}
     */
    public function toArray(Request $request): array
    {
        $payment = PersonalPaymentResource::make($this->resource)->toArray($request);
        unset($payment['shared']);

        return $payment;
    }
}
