<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Personal\Debts\PersonalDebt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Which of the caller's cards paid an entry of the ledger.
 *
 * @property array{entryId: int, card: PersonalDebt|null} $resource
 */
final class EntryCardResource extends JsonResource
{
    /**
     * @return array{entry_id: int, card: array{id: string, name: string}|null}
     */
    public function toArray(Request $request): array
    {
        $card = $this->resource['card'];

        return [
            'entry_id' => $this->resource['entryId'],
            /** The card; null when no card did. */
            'card' => $card instanceof PersonalDebt ? ['id' => $card->id, 'name' => $card->name] : null,
        ];
    }
}
