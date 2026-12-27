<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StoreDebtLoanBalancesRequest;
use App\Http\Resources\PersonalDebtResource;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtLoanBalance;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\PersonalDebt;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Personal Debt Loans', "The loans of the caller's own collected debts, which are paid together. Private to the caller.")]
final class DebtLoanBalanceController extends Controller
{
    /**
     * Set Personal Debt Loan Balances
     *
     * Sets what is owed on some or all loans of one of the caller's own collected debts in a `month` (`YYYY-MM`), such as what the latest invoice says. A balance is what is owed before that month's payment, as the lender shows it, without interest not yet paid. Each loan goes on from its latest balance, and a loan that is left out goes on as it was. All are stored, or none. 0 clears a loan, and more than 0 brings a cleared one back. `borrowed_minor` tells how much of a balance is new borrowing, for the history alone. Balances of the same month are replaced (200); when any is added the answer is 201. Closed months never change, and the open ones follow but keep what was typed on their lines. The answer is the debt in full. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts, one that is made of loans.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "A loan is not one of that debt, or the debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, a loan is there twice, the debt is not made of loans, the month is before a loan or closed, the loans are too large together, one lacks a minimum, or something is borrowed with the first balance of a loan or above its balance: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreDebtLoanBalancesRequest $request, PersonalDebt $debt, LoanEditor $editor): JsonResponse
    {
        $isAdded = $editor->setBalances($debt, $request->month(), $request->balances($debt->currency), $request->borrowed($debt->currency));

        return PersonalDebtResource::make(DebtView::find($request->user(), $debt->id))->response()->setStatusCode($isAdded ? 201 : 200);
    }

    /**
     * Delete Personal Debt Loan Balance
     *
     * Deletes a balance of a loan of one of the caller's own collected debts that was entered by mistake, so that the loan goes on from the one before it. The first one cannot be deleted (422): replace it, or delete the loan. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts, one that is made of loans.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('debtLoan', 'The id of a loan of that debt.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('loanBalance', 'The id of a balance of that loan.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The balance is not one of that loan, the loan not one of that debt, or the debt not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The balance is the first of the loan, its month is closed, the loans would be too large together, or one would lack a minimum.', type: 'array{message: string}')]
    public function destroy(PersonalDebt $debt, DebtLoan $debtLoan, DebtLoanBalance $loanBalance, LoanEditor $editor): Response
    {
        $editor->removeBalance($loanBalance);

        return response()->noContent();
    }
}
