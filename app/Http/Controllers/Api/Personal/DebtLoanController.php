<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StoreDebtLoansRequest;
use App\Http\Requests\Api\Personal\UpdateDebtLoanRequest;
use App\Http\Resources\PersonalDebtLoanResource;
use App\Http\Resources\PersonalDebtResource;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\PersonalDebt;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

#[Group('Personal Debt Loans', "The loans of the caller's own collected debts, which are paid together. Private to the caller.")]
final class DebtLoanController extends Controller
{
    /**
     * Add Personal Debt Loans
     *
     * Adds loans to one of the caller's own collected debts from a `month` on (`YYYY-MM`), after those there are. A balance is what is owed before that month's payment, as the lender shows it, without interest not yet paid. The payment does not change by itself when it is a fixed amount: compare it with `minimums` of the debt, and ask the owner. Own debts that are now among the loans go in `move_debt_ids`, with `came_with_move` on the loans they became: from `month` on they make no lines and owe nothing. A debt that is paid off is active again. Closed months never change, and the open ones follow but keep what was typed on their lines. The answer is the debt in full. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts, one that is made of loans.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt, or one that would move, is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the debt is not made of loans or gets more than 20, the loans are too large together, the month is before the debt or closed, a loan lacks a minimum or a debt cannot move: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreDebtLoansRequest $request, PersonalDebt $debt, LoanEditor $editor): JsonResponse
    {
        $user = $request->user();
        $moves = array_values($user->personalDebts()->findOrFail($request->movedDebtIds())->all());
        $editor->add($debt, $request->month(), $request->loans($debt->currency), $moves);

        return PersonalDebtResource::make(DebtView::find($user, $debt->id))->response()->setStatusCode(201);
    }

    /**
     * Update Personal Debt Loan
     *
     * Changes the name of a loan of one of the caller's own collected debts, or `is_new`, whether it was taken in its first month, which only the history goes by. A field left out stays as it is. What is owed on it is changed with new balances, and its interest and minimum with new terms. The answer is the loan. It is private to the token's owner. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts, one that is made of loans.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('debtLoan', 'The id of a loan of that debt.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The loan is not one of that debt, or the debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, or the loan came with a move or is in the older balances of the debt, so that it cannot be new: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdateDebtLoanRequest $request, PersonalDebt $debt, DebtLoan $debtLoan, LoanEditor $editor): PersonalDebtLoanResource
    {
        // Both, or none.
        DB::transaction(function () use ($request, $debtLoan, $editor): void {
            if ($request->has('is_new')) {
                $editor->mark($debtLoan, $request->boolean('is_new'));
            }

            if ($request->has('name')) {
                $editor->rename($debtLoan, $request->string('name')->toString());
            }
        });

        return PersonalDebtLoanResource::make(DebtView::find($request->user(), $debt->id)->loan($debtLoan->id));
    }

    /**
     * Delete Personal Debt Loan
     *
     * Deletes a loan of one of the caller's own collected debts that was entered by mistake, with its balances and terms. It is refused (422) for the only loan, for the last one that came with a move, which is undone instead, for the last one that the older balances of the debt are about, and when the debt has a closed line or an actual amount in the first month of the loan or later: set the balance of a loan that is paid off to 0. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts, one that is made of loans.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('debtLoan', 'The id of a loan of that debt.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The loan is not one of that debt, or the debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The loan is the only one, the last that came with a move or that the older balances are about, or has been paid on, or another loan would lack a minimum.', type: 'array{message: string}')]
    public function destroy(PersonalDebt $debt, DebtLoan $debtLoan, LoanEditor $editor): Response
    {
        $editor->remove($debtLoan);

        return response()->noContent();
    }
}
