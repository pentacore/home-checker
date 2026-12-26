<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The entries of the ledger one member has a part in, for what is worked out about them. The queries are the same two
 * however many entries there are, and nothing is locked.
 */
final class MemberEntries
{
    /**
     * What the member paid or holds a share above zero of, deactivated or not, in the order of its days.
     *
     * @param  CarbonImmutable  $from  The first day, and `$to` the last one.
     * @return list<MemberEntry>
     */
    public static function of(User $member, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $self = Party::of(PartyType::Member, $member->id);
        $held = fn (Builder $shares): Builder => $shares->where('party_type', $self->type)->where('party_id', $self->id)->where('amount_minor', '>', 0);

        $entries = $member->householdOrFail()->ledgerEntries()
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()])
            ->where(fn (Builder $entries): Builder => $entries
                ->where(fn (Builder $paid): Builder => $paid->where('payer_type', $self->type)->where('payer_id', $self->id))
                ->orWhereHas('shares', $held))
            ->with('shares')
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get();

        return array_values($entries->map(fn (LedgerEntry $entry): MemberEntry => new MemberEntry(
            $entry->id,
            $entry->kind,
            $entry->occurred_on,
            $entry->description,
            $entry->category_id,
            $entry->payer()->equals($self),
            $entry->base_total_minor,
            $entry->shares->first(fn (LedgerShare $share): bool => $share->party()->equals($self))->base_amount_minor ?? 0,
        ))->all());
    }
}
