<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\OwnLedger;
use App\Ledger\Party;
use App\Ledger\PartyNames;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A ledger entry as one of its parties sees it: their own share, and not that others hold any.
 *
 * @property LedgerEntry $resource
 */
final class OwnLedgerEntryResource extends JsonResource
{
    /**
     * @param  LedgerEntry  $resource  With its shares loaded: see `EntryQuery::prepare()`.
     * @param  Party  $caller  Who looks at it.
     */
    public function __construct(LedgerEntry $resource, private readonly PartyNames $names, private readonly Party $caller)
    {
        parent::__construct($resource);
    }

    /**
     * One page of the entries the caller is part of, for the API and for their own ledger page.
     */
    public static function pageOf(OwnLedger $ledger): AnonymousResourceCollection
    {
        $page = $ledger->entries();

        return self::collection($page->entries->through(fn (LedgerEntry $entry): self => new self($entry, $page->names, $ledger->caller)));
    }

    /**
     * @return array{id: int, kind: EntryKind, occurred_on: string, description: string, category_id: int|null, payer_name: string, own_share: MoneyResource, total: MoneyResource|null}
     */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $ownShare = (int) $entry->shares
            ->filter(fn (LedgerShare $share): bool => $share->party()->equals($this->caller))
            ->sum('amount_minor');

        return [
            'id' => $entry->id,
            /** `expense` (split between several), `debt` (an IOU) or `payment` (money handed over to settle a debt). */
            'kind' => $entry->kind,
            /** The day it happened, `Y-m-d`. */
            'occurred_on' => $entry->occurred_on->toDateString(),
            'description' => $entry->description,
            /** The category the money went to; null when it has none. It may be one that is removed. */
            'category_id' => $entry->category_id,
            /** Who paid. */
            'payer_name' => $this->names->name($entry->payer()),
            /** What the caller holds of it, in the currency of the entry; zero when they paid for others only. */
            'own_share' => MoneyResource::make(Money::of($ownShare, $entry->currency)),
            /** What was paid, in the currency of the entry; null unless the caller paid it. */
            'total' => $entry->payer()->equals($this->caller) ? MoneyResource::make($entry->total) : null,
        ];
    }
}
