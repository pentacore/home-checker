<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use App\Personal\ShareLevel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Someone who shares with the caller, and what there is to see.
 *
 * @property array{owner: User, level: ShareLevel, includesExpenses: bool} $resource
 */
final class SharedPageResource extends JsonResource
{
    /**
     * @return array{owner_id: int, name: string, views: list<'months'|'payments'|'expenses'>}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The id to ask for what they share with. */
            'owner_id' => $this->resource['owner']->id,
            'name' => $this->resource['owner']->name,
            /** What can be asked for: `payments`, and `months` for the whole page, which is the months, those to come and the debts, and `expenses` for their expenses and their overview, when they share those too. */
            'views' => [
                ...($this->resource['level'] === ShareLevel::All ? ['months'] : []),
                'payments',
                ...($this->resource['includesExpenses'] ? ['expenses'] : []),
            ],
        ];
    }
}
