<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\SharePersonalExpenseRequest;
use App\Http\Resources\LedgerEntryResource;
use App\Ledger\EntryQuery;
use App\Ledger\PartyNames;
use App\Personal\Expenses\ExpenseSharer;
use App\Personal\Expenses\PersonalExpense;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;

#[Group('Personal Expenses', "What the caller bought for themselves, beside their shares of the household's ledger. Private to the caller.")]
final class ExpenseSharingController extends Controller
{
    /**
     * Share Personal Expense
     *
     * Moves one of the caller's own expenses to the household's ledger, to be split with others: the expense is deleted and becomes the entry in the body, both or neither. After that everyone who sees the ledger can read it, with its text and amount, and it cannot be taken back into the private page, so do it only when the owner asks for it. The body is that of a new ledger entry, of the kind `expense` and with the caller as `payer`; amounts are in minor units (öre, cent). Nothing is copied from the expense but its category, when `category_id` is left out, and the card that paid, when `debt_id` is left out; `debt_id` names another card, or null for none, and nobody else is told of it. When the caller's month of `occurred_on` has `counts_ledger` false, the entry is in no figure of that month, and an expense that was in `left` no longer is: tell the owner so first. It is only for managers. The token needs the `create`, `delete` and `personal` abilities.
     */
    #[PathParameter('expense', "The id of one of the caller's own expenses.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have all of the `create`, the `delete` and the `personal` ability, or the caller is a contributor.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The expense or the card is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month of the expense is closed, or that of the entry when a card paid.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the entry is not an expense the caller paid, the shares do not add up, no exchange rate can be had, or the card is not in use in the month of the entry: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function __invoke(SharePersonalExpenseRequest $request, PersonalExpense $expense, ExpenseSharer $sharer): JsonResponse
    {
        $user = $request->user();
        $household = $user->householdOrFail();
        $id = $request->cardId();
        $paidWith = $request->has('debt_id') ? ['card' => $id === null ? null : $user->personalDebts()->findOrFail($id)] : [];
        $entry = $sharer->share($expense, $user, $request->entry(), $paidWith);

        return LedgerEntryResource::make(EntryQuery::prepare($household, $entry), PartyNames::for($household))->response()->setStatusCode(201);
    }
}
