<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\UpdatePersonalDebtPaidRequest;
use App\Http\Resources\PersonalDebtSummaryResource;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;

#[Group('Personal Debts', "The caller's own loans, credit cards and instalments, with what is left, how they are paid and when they are paid off. Private to the caller.")]
final class DebtPaidController extends Controller
{
    /**
     * Set What Was Paid On Personal Debt
     *
     * Sets what was really paid on one of the caller's own debts in an open month of theirs, `month` being `YYYY-MM`, whether or not the debt has a line in it: the line is changed, or an extra payment is added. `payable` of the debt has the months that can be chosen, each with the amounts to offer: `planned`, `lowest` and `all`. 0 means that nothing was paid, and null takes the amount away, so that the plan counts again; without a line null does nothing. The forecast and later open months follow. The answer is the debt as in the list. It is private to the token's owner. The token needs the `create`, `update` and `personal` abilities.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have all of the `create`, `update` and `personal` abilities.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The month is not a `YYYY-MM`, the caller has not opened it, or the debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the debt has moved into another by then, or it is not owed that month.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdatePersonalDebtPaidRequest $request, CarbonImmutable $month, PersonalDebt $debt, PersonalMonthEditor $editor): PersonalDebtSummaryResource
    {
        $editor->payDebt(PersonalMonth::openedBy($request->user(), $month), $debt, $request->changes($debt->currency));

        return PersonalDebtSummaryResource::make(DebtView::find($request->user(), $debt->id));
    }
}
