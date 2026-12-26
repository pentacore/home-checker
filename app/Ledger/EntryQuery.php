<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Households\Household;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The reading side of the ledger: a household's entries as the API lists them, newest day first, with their shares and
 * the names of their parties loaded up front. The number of queries does not depend on the number of entries.
 */
final class EntryQuery
{
    /** How many entries one page holds. */
    public const int PAGE_SIZE = 50;

    /**
     * One page of the household's entries, newest day first and the later entry first within a day.
     *
     * `kind` keeps one kind of entry, `from` and `to` (days as `Y-m-d`, both ends included) a span of days, and `party`
     * the entries a party paid or holds a share of. With `with` as well, the entries in which one of the two paid and
     * the other holds a share, and the page can say what each did to what `with` owes `party` (`EntryPage::pairEffect()`),
     * so that the effects of the entries add up to the balance of the pair. `cursor` is read by the paginator itself.
     *
     * @param  array{kind?: EntryKind, party?: Party, with?: Party, from?: string, to?: string}  $filters
     */
    public static function page(Household $household, array $filters): EntryPage
    {
        $party = $filters['party'] ?? null;
        $with = $filters['with'] ?? null;
        $kind = $filters['kind'] ?? null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $names = PartyNames::for($household);

        $entries = $household->ledgerEntries()
            ->with('shares')
            ->latest('occurred_on')
            ->orderByDesc('id')
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind?->value))
            ->when($from !== null, fn (Builder $query) => $query->where('occurred_on', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where('occurred_on', '<=', $to))
            ->when($party !== null && $with === null, fn (Builder $query) => $query->where(
                fn (Builder $query) => self::paidBy($query, $party)->orWhere(fn (Builder $query): Builder => self::holdsAShare($query, $party)),
            ))
            ->when($party !== null && $with !== null, fn (Builder $query) => $query->where(
                fn (Builder $query) => $query
                    ->where(fn (Builder $query) => self::paidBy($query, $party)->where(fn (Builder $query): Builder => self::holdsAShare($query, $with, positive: true)))
                    ->orWhere(fn (Builder $query) => self::paidBy($query, $with)->where(fn (Builder $query): Builder => self::holdsAShare($query, $party, positive: true))),
            ))
            ->cursorPaginate(self::PAGE_SIZE)
            ->withQueryString();

        foreach ($entries->items() as $entry) {
            self::prepare($household, $entry);
        }

        return new EntryPage($entries, $names, $party, $with);
    }

    /**
     * The entries of their household someone can see: a manager all of them, and anyone else those they paid or hold a share of.
     *
     * @return Builder<LedgerEntry>
     */
    public static function seenBy(User $reader): Builder
    {
        $self = Party::of(PartyType::Member, $reader->id);

        return $reader->householdOrFail()->ledgerEntries()->getQuery()
            ->unless($reader->isManager(), fn (Builder $query) => $query->where(
                fn (Builder $query) => self::paidBy($query, $self)->orWhere(fn (Builder $query): Builder => self::holdsAShare($query, $self)),
            ));
    }

    /**
     * The entry ready to be shown: its shares loaded and in the order they were given, and its household and the entry of
     * each share set, so that its amounts in the base currency read the household's currency without a query of their own.
     */
    public static function prepare(Household $household, LedgerEntry $entry): LedgerEntry
    {
        $entry->setRelation('household', $household);
        $entry->setRelation('shares', $entry->loadMissing('shares')->shares->sortBy('id')->values());

        foreach ($entry->shares as $share) {
            $share->setRelation('entry', $entry);
        }

        return $entry;
    }

    /**
     * @param  Builder<LedgerEntry>  $query
     * @return Builder<LedgerEntry>
     */
    private static function paidBy(Builder $query, Party $party): Builder
    {
        return $query->where('payer_type', $party->type->value)->where('payer_id', $party->id);
    }

    /**
     * @param  Builder<LedgerEntry>  $query
     * @param  bool  $positive  Only a share above zero counts, as for a balance.
     * @return Builder<LedgerEntry>
     */
    private static function holdsAShare(Builder $query, Party $party, bool $positive = false): Builder
    {
        return $query->whereHas('shares', fn (Builder $shares) => $shares
            ->where('party_type', $party->type->value)
            ->where('party_id', $party->id)
            ->when($positive, fn (Builder $shares) => $shares->where('amount_minor', '>', 0)));
    }
}
