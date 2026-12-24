<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Households\Household;
use App\Households\MemberRole;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Household $resource
 */
final class HouseholdResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, base_currency: string, payer_id: int|null, transfer_rounding: MoneyResource, members: list<array{id: int, name: string, locale: string, role: MemberRole, active: bool}>}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            /** The currency totals are shown and settled in. */
            'base_currency' => $this->resource->base_currency,
            /** The member who pays the bills; the others transfer to them. */
            'payer_id' => $this->resource->payer_id,
            /** The transfer of a member on a share of the costs is rounded up to a multiple of this amount. */
            'transfer_rounding' => MoneyResource::make(Money::of($this->resource->transfer_rounding_minor, $this->resource->base_currency)),
            /** The people with a login in the household, by id. A deactivated one (`active` false) can no longer sign in, but old months and the ledger still name them. */
            'members' => array_values($this->resource->members->sortBy('id')->map(fn ($member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'locale' => $member->locale,
                'role' => $member->role,
                'active' => $member->isActive(),
            ])->all()),
        ];
    }
}
