<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Households\MemberRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A member as the managers of the household see them. No address and nothing about how they sign in.
 *
 * @property User $resource
 */
final class MemberResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, locale: string, role: MemberRole, active: bool, deactivated_at: string|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            /** The language of the app for the member, `sv` or `en`. */
            'locale' => $this->resource->locale,
            /** `manager` runs the household, `contributor` sees only what concerns them. */
            'role' => $this->resource->role,
            /** Whether the member can sign in. */
            'active' => $this->resource->isActive(),
            /** When the member was deactivated, ISO 8601; null for an active one. */
            'deactivated_at' => $this->resource->deactivated_at?->toIso8601String(),
        ];
    }
}
