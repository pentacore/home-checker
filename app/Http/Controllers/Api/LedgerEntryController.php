<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListLedgerEntriesRequest;
use App\Http\Requests\Api\StoreLedgerEntryRequest;
use App\Http\Requests\Api\UpdateLedgerEntryRequest;
use App\Http\Resources\LedgerEntryResource;
use App\Ledger\EntryQuery;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Ledger\PartyNames;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

#[Group('Ledger Entries', 'Who paid what for whom: expenses shared between members and contacts, short-term debts and the payments that settle them.')]
final class LedgerEntryController extends Controller
{
    /**
     * List Ledger Entries
     *
     * Returns the ledger entries of the caller's household, newest day first, 50 to a page; the token needs the `read` ability. Each entry has its payer, its total in its own currency and in the base currency, and its shares. Filter by `kind`, by `from` and `to` day, and by `party` (the entries a member or contact paid or holds a share of, as `member:3` or `contact:2`). With `party` and `with` the list is the entries between the two, and each carries a `pair_effect` in the base currency: what it added to what `with` owes `party`, below zero when it added to what `party` owes `with`. The effects add up to the balance of the pair, so this is how a balance is explained line by line. Follow `meta.next_cursor` for the next page.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A filter is invalid.', type: 'array{message: string, errors: array<string, list<string>>}')]
    public function index(ListLedgerEntriesRequest $request): AnonymousResourceCollection
    {
        $page = EntryQuery::page($request->user()->householdOrFail(), $request->filters());

        return LedgerEntryResource::collection(
            $page->entries->through(fn (LedgerEntry $entry): LedgerEntryResource => new LedgerEntryResource($entry, $page->names, $page->pairEffect($entry))),
        );
    }

    /**
     * Show Ledger Entry
     *
     * Returns one ledger entry of the caller's household with its shares; the token needs the `read` ability.
     */
    #[PathParameter('entry', "The id of an entry of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The entry does not exist in the caller's household.", type: 'array{message: string}')]
    public function show(Request $request, LedgerEntry $entry): LedgerEntryResource
    {
        $household = $request->user()->householdOrFail();

        return LedgerEntryResource::make(EntryQuery::prepare($household, $entry), PartyNames::for($household));
    }

    /**
     * Add Ledger Entry
     *
     * Records an expense, a debt or a payment in the caller's household; the token needs the `create` ability. `payer` paid `total_minor` of `currency` on `occurred_on`, and `parts` say who it was for. An expense is divided by `split`: `equal` evenly (the remainder goes to the earlier parts), `amounts` by the `amount_minor` of each part, which must add up to the total, or `percentages` by the `percent` of each part, which must add up to exactly 100. The payer may be one of the parts: their own share, which is nobody's debt; at least one other part must hold something. A `debt` (an IOU) or `payment` (money handed over to settle a debt) names exactly one other party in `parts`, who holds the whole total, and `split` is ignored. Every party is a member or contact of the household, as `{type, id}`: see the ledger parties. A deactivated member can only be named in a payment. In another currency than the base currency the total is converted at the rate of `occurred_on`, fetched from the exchange rate source (503 when none can be had: nothing is recorded), or at the `rate` typed by hand, which is kept and marked. The base shares are exact: they add up to the base total. A total that is worth less than the smallest unit of the base currency is refused. `category_id` is what the money went to, one of the household's categories; it changes no balance. The answer is the entry with its shares.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is invalid, a party is not in the household or is a deactivated member, the shares do not add up to the total, or a rate is given for the base currency.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    #[ResponseDoc(503, 'No exchange rate can be had right now. Nothing was recorded.', type: 'array{message: string}')]
    public function store(StoreLedgerEntryRequest $request, EntryRecorder $recorder): JsonResponse
    {
        $household = $request->user()->householdOrFail();
        $entry = $recorder->record($household, $request->user(), $request->entry());

        return LedgerEntryResource::make(EntryQuery::prepare($household, $entry), PartyNames::for($household))->response()->setStatusCode(201);
    }

    /**
     * Update Ledger Entry
     *
     * Replaces an entry of the caller's household with a new one made from the same body as an addition, in one step: the shares are rewritten, the entry keeps its id and its author, and the audit trail records who changed it and from what. Everything must be sent again, except `category_id`: left out, the entry keeps the one it has, and null takes it away. A deactivated member the entry already names can stay on it. The token needs the `update` ability.
     */
    #[PathParameter('entry', "The id of an entry of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The entry does not exist in the caller's household.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is invalid, a party is not in the household or is a deactivated member the entry did not name, the shares do not add up to the total, or a rate is given for the base currency. The entry is unchanged.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    #[ResponseDoc(503, 'No exchange rate can be had right now. The entry is unchanged.', type: 'array{message: string}')]
    public function update(UpdateLedgerEntryRequest $request, LedgerEntry $entry, EntryRecorder $recorder): LedgerEntryResource
    {
        $household = $request->user()->householdOrFail();
        $entry->setRelation('household', $household);

        return LedgerEntryResource::make(EntryQuery::prepare($household, $recorder->replace($entry, $request->user(), $request->entry())), PartyNames::for($household));
    }

    /**
     * Delete Ledger Entry
     *
     * Deletes an entry of the caller's household with its shares, and the balances change with it. The deletion is recorded in the audit trail. The token needs the `delete` ability.
     */
    #[PathParameter('entry', "The id of an entry of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The entry does not exist in the caller's household.", type: 'array{message: string}')]
    public function destroy(LedgerEntry $entry, EntryRecorder $recorder): Response
    {
        $recorder->remove($entry);

        return response()->noContent();
    }
}
