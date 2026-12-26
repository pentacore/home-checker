<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\UpdateEntryCardRequest;
use App\Http\Resources\EntryCardResource;
use App\Ledger\LedgerEntry;
use App\Personal\Expenses\CardMarks;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;

#[Group('Personal Expenses', "What the caller bought for themselves, beside their shares of the household's ledger. Private to the caller.")]
final class CardMarkController extends Controller
{
    /**
     * Update Card of Ledger Entry
     *
     * Says which of the caller's own cards paid an expense in the household's ledger that the caller paid, or with `debt_id` null that none did. It then leaves the caller's money with the bill of the card and not on its day. It does not change the entry, the shares or any balance, and nobody else sees it in the ledger: it is private to the token's owner, and to those the owner shares the whole page with including the expenses. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('entry', 'The id of an expense in the ledger that the caller paid.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "There is no such expense that the caller paid, or the card is not one of the caller's debts.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The caller has closed the month of the entry.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The debt is not a card, or not in use in the month of the entry.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdateEntryCardRequest $request, LedgerEntry $entry, CardMarks $marks): EntryCardResource
    {
        $id = $request->cardId();
        $card = $id === null ? null : $request->user()->personalDebts()->findOrFail($id);
        $marks->set($request->user(), $entry, $card);

        return EntryCardResource::make(['entryId' => $entry->id, 'card' => $card]);
    }
}
