<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Ledger\LedgerShare;
use App\Ledger\PartyNames;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What one party holds of an entry.
 *
 * @property LedgerShare $resource
 */
final class LedgerShareResource extends JsonResource
{
    public function __construct(LedgerShare $resource, private readonly PartyNames $names)
    {
        parent::__construct($resource);
    }

    /**
     * @return array{party: array{type: 'member'|'contact', id: int, name: string}, amount: MoneyResource, base_amount: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        return [
            /** Who holds the share, a member or contact. A share of the payer is their own part and nobody's debt. */
            'party' => $this->names->describe($this->resource->party()),
            /** What the party holds, in the currency of the entry. */
            'amount' => MoneyResource::make($this->resource->amount()),
            /** The same in the base currency, which the balances are made of; the base shares add up to the base total. */
            'base_amount' => MoneyResource::make($this->resource->baseAmount()),
        ];
    }
}
