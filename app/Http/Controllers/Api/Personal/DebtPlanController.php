<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StorePersonalDebtPlanRequest;
use App\Http\Resources\PersonalDebtResource;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtPlan;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Personal Debt Plans', "How the caller's own debts are paid over time. Private to the caller.")]
final class DebtPlanController extends Controller
{
    /**
     * Set Personal Debt Plan
     *
     * Sets how one of the caller's own debts is paid from a month on (`from`, `YYYY-MM`): the way, the amount and how often. A collected debt is paid every month, by a fixed amount for all its loans (`same`) or by their minimums (`minimum`). Try it first to see what it does. A plan from the same month is replaced (200), else one is added (201); earlier ones stay. A later one stays too and takes over in its month, unless `replace_later` is true, which deletes every later one: with it the debt gets the forecast that a try of the same plan shows. Closed months never change, and the open ones follow but keep what was typed on their lines. The answer is the debt in full. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the way of paying is not for this kind of debt, a month is before the debt, closed or already paid, or an ended card would owe something: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalDebtPlanRequest $request, PersonalDebt $debt, DebtEditor $editor): JsonResponse
    {
        $plan = $editor->setPlan($debt, $request->plan(), $request->boolean('replace_later'));

        return PersonalDebtResource::make(DebtView::find($request->user(), $debt->id))->response()->setStatusCode($plan->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete Personal Debt Plan
     *
     * Deletes a plan of one of the caller's own debts, so that the one before it applies from its month on. The first one cannot be deleted (422): replace it, or delete the debt. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[PathParameter('debtPlan', 'The id of a plan of that debt.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The plan is not one of that debt, or the debt is not one of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The plan is the first of the debt, its month is closed or already paid, or an ended card would owe something.', type: 'array{message: string}')]
    public function destroy(PersonalDebt $debt, PersonalDebtPlan $debtPlan, DebtEditor $editor): Response
    {
        $editor->removePlan($debtPlan);

        return response()->noContent();
    }
}
