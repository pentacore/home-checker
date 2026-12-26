<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StoreDebtLoanTermsRequest;
use App\Http\Resources\PersonalDebtResource;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtLoanTerms;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\LoanEditor;
use App\Personal\Debts\PersonalDebt;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Personal Debt Loans', "The loans of the caller's own collected debts, which are paid together. Private to the caller.")]
final class DebtLoanTermsController extends Controller
{
    /**
     * Set Personal Debt Loan Terms
     *
     * Sets the yearly interest and the minimum of a loan of one of the caller's own collected debts from a month on (`from`, `YYYY-MM`). It does not change a fixed payment, only how it is divided; paid by the minimums, the payment follows. Terms from the same month are replaced (200), else they are added (201); earlier ones stay. Closed months never change, and the open ones follow but keep what was typed on their lines. The answer is the debt in full. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts, one that is made of loans.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('debtLoan', 'The id of a loan of that debt.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The loan is not one of that debt, or the debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the month is before the loan, closed or already paid, or a loan lacks a minimum: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreDebtLoanTermsRequest $request, PersonalDebt $debt, DebtLoan $debtLoan, LoanEditor $editor): JsonResponse
    {
        $terms = $editor->setTerms($debtLoan, $request->terms());

        return PersonalDebtResource::make(DebtView::find($request->user(), $debt->id))->response()->setStatusCode($terms->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete Personal Debt Loan Terms
     *
     * Deletes terms of a loan of one of the caller's own collected debts, so that the ones before them apply from their month on. The first ones cannot be deleted (422): replace them, or delete the loan. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts, one that is made of loans.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('debtLoan', 'The id of a loan of that debt.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('loanTerms', 'The id of terms of that loan.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The terms are not of that loan, the loan not one of that debt, or the debt not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The terms are the first of the loan, their month is closed or already paid, or a loan would lack a minimum.', type: 'array{message: string}')]
    public function destroy(PersonalDebt $debt, DebtLoan $debtLoan, DebtLoanTerms $loanTerms, LoanEditor $editor): Response
    {
        $editor->removeTerms($loanTerms);

        return response()->noContent();
    }
}
