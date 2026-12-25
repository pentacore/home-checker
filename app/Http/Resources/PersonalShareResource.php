<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use App\Personal\ShareLevel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * How much the caller shares with another member.
 *
 * @property array{member: User, level: ShareLevel|null} $resource
 */
final class PersonalShareResource extends JsonResource
{
    /**
     * @return array{member_id: int, name: string, level: 'none'|'picked'|'all'}
     */
    public function toArray(Request $request): array
    {
        return [
            'member_id' => $this->resource['member']->id,
            'name' => $this->resource['member']->name,
            /** `none`, `picked` for the payments that have `shared` on and the payments of the debts that have, or `all` for the whole page. */
            'level' => $this->resource['level']->value ?? 'none',
        ];
    }
}
