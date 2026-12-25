<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StorePersonalDebtRateRequest;
use App\Http\Resources\PersonalDebtResource;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtRate;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Personal Debt Rates', "The interest and fee of the caller's own debts over time. Private to the caller.")]
final class DebtRateController extends Controller
{
    /**
     * Set Personal Debt Rate
     *
     * Sets the yearly interest and the fee of each payment of one of the caller's own debts from a month on (`from`, `YYYY-MM`). It moves no payment and changes no amount that is paid. A rate from the same month is replaced (200), else one is added (201); earlier ones stay. Closed months never change, and the open ones follow but keep what was typed on their lines. The answer is the debt in full. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the month is before the debt, closed or already paid, or an ended card would owe something: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalDebtRateRequest $request, PersonalDebt $debt, DebtEditor $editor): JsonResponse
    {
        $rate = $editor->setRate($debt, $request->rate());

        return PersonalDebtResource::make(DebtView::find($request->user(), $debt->id))->response()->setStatusCode($rate->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete Personal Debt Rate
     *
     * Deletes a rate of one of the caller's own debts, so that the one before it applies from its month on. The first one cannot be deleted (422): replace it, or delete the debt. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('debtRate', 'The id of a rate of that debt.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The rate is not one of that debt, or the debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The rate is the first of the debt, its month is closed or already paid, or an ended card would owe something.', type: 'array{message: string}')]
    public function destroy(PersonalDebt $debt, PersonalDebtRate $debtRate, DebtEditor $editor): Response
    {
        $editor->removeRate($debtRate);

        return response()->noContent();
    }
}
