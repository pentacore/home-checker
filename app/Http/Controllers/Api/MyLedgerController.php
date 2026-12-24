<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListMyLedgerEntriesRequest;
use App\Http\Resources\OwnBalanceResource;
use App\Http\Resources\OwnLedgerEntryResource;
use App\Ledger\Balance;
use App\Ledger\BalanceCalculator;
use App\Ledger\EntryQuery;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyNames;
use App\Ledger\PartyType;
use App\Money\Money;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Me', 'The signed-in person and their own settings.')]
final class MyLedgerController extends Controller
{
    /**
     * List My Ledger Entries
     *
     * Returns the ledger entries the caller paid or holds a share of, newest day first, 50 to a page. Each says who paid and the caller's own share, not who else holds one; the `total` is given only when the caller paid. Follow `meta.next_cursor` for the next page. Contributors can use it too. The token needs the `read` ability.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The cursor is not one this list handed out.', type: 'array{message: string, errors: array<string, list<string>>}')]
    public function entries(ListMyLedgerEntriesRequest $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $caller = Party::of(PartyType::Member, $user->id);
        $page = EntryQuery::page($user->householdOrFail(), ['party' => $caller]);

        return OwnLedgerEntryResource::collection(
            $page->entries->through(fn (LedgerEntry $entry): OwnLedgerEntryResource => new OwnLedgerEntryResource($entry, $page->names, $caller)),
        );
    }

    /**
     * List My Ledger Balances
     *
     * Returns what the caller and each other person owe each other after the two directions are netted, the largest first: the `name` of the other and the `amount` in the base currency, above zero when they owe the caller and below zero when the caller owes them. Someone the caller is settled up with is not listed, nor is what others owe each other. Contributors can use it too. The token needs the `read` ability.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function balances(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $household = $user->householdOrFail();
        $caller = Party::of(PartyType::Member, $user->id);
        $names = PartyNames::for($household);

        $own = array_filter(
            BalanceCalculator::for($household)->pairs(),
            fn (Balance $balance): bool => $balance->creditor->equals($caller) || $balance->debtor->equals($caller),
        );

        return OwnBalanceResource::collection(array_map(fn (Balance $balance): array => $balance->creditor->equals($caller)
            ? ['name' => $names->name($balance->debtor), 'amount' => $balance->amount]
            : ['name' => $names->name($balance->creditor), 'amount' => Money::of(-$balance->amount->minor, $balance->amount->currency)],
            array_values($own)));
    }
}
