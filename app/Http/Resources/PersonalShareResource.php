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
 * @property array{member: User, level: ShareLevel|null, includesExpenses: bool|null} $resource
 */
final class PersonalShareResource extends JsonResource
{
    /**
     * @return array{member_id: int, name: string, level: 'none'|'picked'|'all', includes_expenses: bool|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'member_id' => $this->resource['member']->id,
            'name' => $this->resource['member']->name,
            /** `none`, `picked` for the payments that have `shared` on and the payments of the debts that have, or `all` for the whole page. */
            'level' => $this->resource['level']->value ?? 'none',
            /** Whether they see the caller's expenses, overview and which card paid too; only ever true with `all`. Null when the whole page is shared and the caller has not said, as when it was shared before there were any expenses: nothing of it is shown then, and the member cannot tell that from a no. */
            'includes_expenses' => $this->resource['includesExpenses'],
        ];
    }
}
