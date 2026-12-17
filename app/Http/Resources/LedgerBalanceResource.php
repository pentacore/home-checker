<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Ledger\BalanceView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What one party owes another, netted over every entry between them.
 *
 * @property BalanceView $resource
 */
final class LedgerBalanceResource extends JsonResource
{
    /**
     * @return array{creditor: array{type: 'member'|'contact', id: int, name: string}, debtor: array{type: 'member'|'contact', id: int, name: string}, amount: MoneyResource, entries: int}
     */
    public function toArray(Request $request): array
    {
        $balance = $this->resource->balance;

        return [
            /** The one who is owed. */
            'creditor' => $this->resource->names->describe($balance->creditor),
            /** The one who owes. */
            'debtor' => $this->resource->names->describe($balance->debtor),
            /** What the debtor owes the creditor after the two directions are netted, in the base currency; always above zero. */
            'amount' => MoneyResource::make($balance->amount),
            /** How many entries make the balance up, in either direction; list them with `party` and `with` of the entries. */
            'entries' => $balance->entries,
        ];
    }
}
