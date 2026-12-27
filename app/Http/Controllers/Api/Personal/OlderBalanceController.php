<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StoreOlderBalancesRequest;
use App\Http\Resources\PersonalDebtHistoryResource;
use App\Personal\Debts\DebtHistoryView;
use App\Personal\Debts\OlderBalance;
use App\Personal\Debts\OlderBalances;
use App\Personal\Debts\PersonalDebt;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Personal Debt History', "What the caller's own debts went through month by month, and what was owed before they were followed. Private to the caller.")]
final class OlderBalanceController extends Controller
{
    /**
     * Set Older Personal Debt Balances
     *
     * Sets what was owed on one of the caller's own debts in months before it was followed, 1 to 120 at once: each before the first month of the debt and at most 10 years back. Only the history goes by them: no month, forecast or payment changes, whatever is closed. All are stored, or none. Those of the same months are replaced (200); when any is added the answer is 201. On a collected debt they are what the loans it began with were owed together, but not those that came with a move, whose debts have their own. A debt with `is_new` takes none. The answer is the history of the debt, with all of them in `older`. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, a month is there twice, not before the debt or too far back, or the debt is new or has no loan of its own from its first month: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreOlderBalancesRequest $request, PersonalDebt $debt, OlderBalances $balances): JsonResponse
    {
        $isAdded = $balances->put($debt, $request->balances($debt->currency));

        return PersonalDebtHistoryResource::make(DebtHistoryView::find($request->user(), $debt->id))->response()->setStatusCode($isAdded ? 201 : 200);
    }

    /**
     * Delete Older Personal Debt Balance
     *
     * Deletes what was entered as owed on one of the caller's own debts in a month before it was followed, by its `id` in `older` of the history. Only the history goes by it. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('olderBalance', 'The id of an older balance of that debt.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The balance is not one of that debt, or the debt is not one of the caller's.", type: 'array{message: string}')]
    public function destroy(PersonalDebt $debt, OlderBalance $olderBalance, OlderBalances $balances): Response
    {
        $balances->remove($olderBalance);

        return response()->noContent();
    }
}
