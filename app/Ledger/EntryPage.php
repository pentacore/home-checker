<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Money\Money;
use Illuminate\Pagination\CursorPaginator;

/**
 * One page of a household's entries as `EntryQuery` reads it, with the names of the parties the entries name and, when
 * the listing is of the entries between two parties, what each entry did to what the second owes the first.
 */
final readonly class EntryPage
{
    /**
     * @param  CursorPaginator<int, LedgerEntry>  $entries  With their shares loaded, in the order they were given.
     */
    public function __construct(
        public CursorPaginator $entries,
        public PartyNames $names,
        private ?Party $party,
        private ?Party $with,
    ) {}

    /**
     * What the entry added to what `with` owes `party`, in the base currency: above zero when `party` paid and `with`
     * holds a share, below zero when `with` paid and `party` holds a share, else zero. As the balance counts it: a
     * share of nothing is nobody's debt. Null when the listing is not of the entries between two parties.
     */
    public function pairEffect(LedgerEntry $entry): ?Money
    {
        if (! $this->party instanceof Party || ! $this->with instanceof Party) {
            return null;
        }

        $payer = $entry->payer();
        $held = fn (Party $holder): int => (int) $entry->shares
            ->filter(fn (LedgerShare $share): bool => $share->amount_minor > 0 && $share->party()->equals($holder))
            ->sum('base_amount_minor');

        $minor = match (true) {
            $payer->equals($this->party) => $held($this->with),
            $payer->equals($this->with) => -$held($this->party),
            default => 0,
        };

        return Money::of($minor, $entry->household->base_currency);
    }
}
