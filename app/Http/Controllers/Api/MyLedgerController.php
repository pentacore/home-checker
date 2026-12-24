<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListMyLedgerEntriesRequest;
use App\Http\Resources\OwnBalanceResource;
use App\Http\Resources\OwnLedgerEntryResource;
use App\Ledger\LedgerEntry;
use App\Ledger\OwnLedger;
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
        $ledger = OwnLedger::of($request->user());
        $page = $ledger->entries();

        return OwnLedgerEntryResource::collection(
            $page->entries->through(fn (LedgerEntry $entry): OwnLedgerEntryResource => new OwnLedgerEntryResource($entry, $page->names, $ledger->caller)),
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
        return OwnBalanceResource::collection(OwnLedger::of($request->user())->balances());
    }
}
