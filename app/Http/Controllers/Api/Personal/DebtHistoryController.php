<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\ShowDebtHistoryRequest;
use App\Http\Resources\PersonalDebtHistoryResource;
use App\Http\Resources\PersonalDebtsHistoryResource;
use App\Personal\Debts\DebtHistoryView;
use App\Personal\Debts\HistoryOverview;
use App\Personal\Debts\PersonalDebt;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;

#[Group('Personal Debt History', "What the caller's own debts went through month by month, and what was owed before they were followed. Private to the caller.")]
final class DebtHistoryController extends Controller
{
    /**
     * Show Personal Debts History
     *
     * Returns what all of the caller's own debts went through month by month, in the household's currency at the rates of today, those that are paid off or moved too: what was owed before and after, what was borrowed (`new`), interest and fees (`costs`), what was paid and what was planned, with the same for each debt in `debts`. Beside them are the change over 12 months and all, the interest and fees of the year, what was paid above the plan, the months below it, and `line`, what they come to each month with a forecast for 12 months. A payment with `by_plan` is only what is planned, and `started` is a debt that began to be followed, not new debt: say so. A null is not known, as an exchange rate is missing or a debt has grown past what can be counted: it is not zero. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function index(Request $request): PersonalDebtsHistoryResource
    {
        return PersonalDebtsHistoryResource::make(HistoryOverview::of($request->user()));
    }

    /**
     * Show Personal Debt History
     *
     * Returns what one of the caller's own debts went through month by month, in its own currency, or with `loan` one loan of a collected debt: what was owed before and after, what was borrowed (`new`), interest and fees (`costs`), what was paid and what was planned, and what differs from what was calculated (`corrections`). Beside them are the change over 12 months and all, the interest and fees of the year, what was paid above the plan, the months below it, `line`, what is owed each month with a forecast for 12 months, and `older`, what was owed before it was followed. A payment with `by_plan` is only what is planned, and `started` is what was owed when it began to be followed, not new debt: say so. A null is not known, not zero. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('debt', "The id of one of the caller's own debts.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The debt is not one of the caller's, or the loan not one of that debt.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'The loan is not an id.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function show(ShowDebtHistoryRequest $request, PersonalDebt $debt): PersonalDebtHistoryResource
    {
        return PersonalDebtHistoryResource::make(DebtHistoryView::find($request->user(), $debt->id, $request->loanId()));
    }
}
