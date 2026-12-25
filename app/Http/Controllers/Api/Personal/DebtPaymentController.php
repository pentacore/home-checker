<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StorePersonalDebtPaymentRequest;
use App\Http\Resources\PersonalLineResource;
use App\Money\Money;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonths;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

#[Group('Personal Month Lines', "What was really paid in an open month of the caller's own, and what is only in that month. Private to the caller.")]
final class DebtPaymentController extends Controller
{
    /**
     * Add Personal Debt Payment
     *
     * Adds an extra payment, already made, of one of the caller's own debts to an open month of theirs that it has no line in, `month` being `YYYY-MM`. All of it goes to the debt, in the debt's currency, and the forecast goes on from there. In a month where the debt has a line, enter the higher amount as what was really paid on that line instead (422 here). The answer is the line. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The month is not a `YYYY-MM`, the caller has not opened it, or the debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the debt has a line in the month, or nothing is owed on it then: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalDebtPaymentRequest $request, CarbonImmutable $month, PersonalMonthEditor $editor): JsonResponse
    {
        $user = $request->user();
        $opened = PersonalMonth::openedBy($user, $month);
        $debt = $user->personalDebts()->findOrFail($request->string('debt_id')->toString());
        $added = $editor->addDebtPayment($opened, $debt, Money::of($request->integer('amount_minor'), $debt->currency), $request->note());
        $line = array_find(PersonalMonths::showOrFail($user, $month)->lines, fn (PersonalLineView $line): bool => $line->id === $added->id);

        return PersonalLineResource::make($line ?? throw new ModelNotFoundException)->response()->setStatusCode(201);
    }
}
