<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Households\MemberRole;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property User $resource
 */
final class MeResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, email: string, locale: string, role: MemberRole, household_id: int|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'email' => $this->resource->email,
            /** The language of the app for this person: `sv` or `en`. */
            'locale' => $this->resource->locale,
            /** `manager` runs the household; `contributor` only sees what concerns them, through the tools and paths of `me`. */
            'role' => $this->resource->role,
            'household_id' => $this->resource->household_id,
        ];
    }
}
