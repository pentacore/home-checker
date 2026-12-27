<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StorePersonalDebtBalanceRequest;
use App\Http\Resources\PersonalDebtResource;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtBalance;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Personal Debt Balances', "What was really owed on the caller's own debts, month by month. Private to the caller.")]
final class DebtBalanceController extends Controller
{
    /**
     * Set Personal Debt Balance
     *
     * Sets what is owed on one of the caller's own debts in a `month` (`YYYY-MM`), such as the new bill of a card or what the bank says today: the forecast goes on from the latest balance. A balance is what is owed before that month's payment, as the lender shows it, without interest not yet paid; for a card it is the bill. `borrowed_minor` tells how much of it is new borrowing, for the history alone: ask the owner when the balance is above the forecast. A balance of the same month is replaced (200), else one is added (201). Closed months never change, and the open ones follow but keep what was typed on their lines. The answer is the debt in full. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the month is outside the debt or closed, an ended card would owe something, or something is borrowed on a card, with the first balance or above the balance: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalDebtBalanceRequest $request, PersonalDebt $debt, DebtEditor $editor): JsonResponse
    {
        $balance = $editor->setBalance($debt, $request->month(), Money::of($request->integer('balance_minor'), $debt->currency), $request->borrowed($debt->currency));

        return PersonalDebtResource::make(DebtView::find($request->user(), $debt->id))->response()->setStatusCode($balance->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete Personal Debt Balance
     *
     * Deletes a balance of one of the caller's own debts that was entered by mistake, so that the debt goes on from the one before it. The only one cannot be deleted (422): replace it, or delete the debt. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('debtBalance', 'The id of a balance of that debt.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The balance is not one of that debt, or the debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The balance is the only one, its month is closed, or an ended card would owe something.', type: 'array{message: string}')]
    public function destroy(PersonalDebt $debt, PersonalDebtBalance $debtBalance, DebtEditor $editor): Response
    {
        $editor->removeBalance($debtBalance);

        return response()->noContent();
    }
}
