<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\PartyNames;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Who paid how much on a day and who it was for.
 *
 * @property LedgerEntry $resource
 */
final class LedgerEntryResource extends JsonResource
{
    /**
     * @param  LedgerEntry  $resource  With its shares loaded and its household set: see `EntryQuery::prepare()`.
     * @param  Money|null  $pairEffect  In a listing of the entries between two parties: what the entry added to what the second owes the first.
     */
    public function __construct(LedgerEntry $resource, private readonly PartyNames $names, private readonly ?Money $pairEffect = null)
    {
        parent::__construct($resource);
    }

    /**
     * @return array{id: int, kind: EntryKind, occurred_on: string, description: string, category_id: int|null, payer: array{type: 'member'|'contact', id: int, name: string}, total: MoneyResource, base_total: MoneyResource, rate: string|null, rate_date: string|null, rate_overridden: bool, shares: list<LedgerShareResource>, pair_effect?: MoneyResource, created_by: int|null, created_at: string|null}
     */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;

        return [
            'id' => $entry->id,
            /** `expense` (split between several), `debt` (an IOU) or `payment` (money handed over to settle a debt). */
            'kind' => $entry->kind,
            /** The day it happened, `Y-m-d`. */
            'occurred_on' => $entry->occurred_on->toDateString(),
            'description' => $entry->description,
            /** The category the money went to; null when it has none. It may be one that is removed. */
            'category_id' => $entry->category_id,
            /** Who paid, a member or contact. */
            'payer' => $this->names->describe($entry->payer()),
            /** What was paid, in the currency of the entry. */
            'total' => MoneyResource::make($entry->total),
            /** The same in the base currency at `rate`; equal to `total` when that is the base currency. */
            'base_total' => MoneyResource::make($entry->baseTotal()),
            /** Units of the base currency per unit of the currency of the entry; null in the base currency. */
            'rate' => $entry->rate,
            /** The day the rate belongs to, `Y-m-d`; null when there is no rate. */
            'rate_date' => $entry->rate_date?->toDateString(),
            /** Whether the rate was typed by hand. */
            'rate_overridden' => $entry->rate_overridden,
            /** Who holds what of the total, in the order they were given. */
            'shares' => array_values($entry->shares
                ->map(fn (LedgerShare $share): LedgerShareResource => new LedgerShareResource($share, $this->names))
                ->all()),
            /** In a listing of the entries between two parties: what the entry added to what `with` owes `party`, in the base currency; below zero when it added to what `party` owes `with`. */
            'pair_effect' => $this->when($this->pairEffect instanceof Money, fn (): MoneyResource => MoneyResource::make($this->pairEffect)),
            /** The member who recorded the entry; null if they are gone. */
            'created_by' => $entry->created_by,
            /** When the entry was recorded, ISO 8601. */
            'created_at' => $entry->created_at?->toIso8601String(),
        ];
    }
}
