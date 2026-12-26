<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\ShowPersonalExpensesRequest;
use App\Http\Resources\PersonalOverviewResource;
use App\Personal\Overview\PersonalOverview;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;

#[Group('Personal Overview', "Where the caller's own money went, by category. Private to the caller.")]
final class OverviewController extends Controller
{
    /**
     * Show Personal Overview
     *
     * Returns where the caller's money went, by category, in the twelve months that end with `month` (`YYYY-MM`, the present one when left out): their expenses, their shares of the ledger, their payments and debts, and their part of the household's costs. Amounts are integers in minor units (öre, cent). It is what was the caller's own to pay and not what left their account: `explanation` has the difference to the öre. A month the caller opened before the ledger counted has `counts_ledger` false and nothing of the ledger in it: say so beside it. A month with `running` or `incomplete` on, or without a `total`, is not whole: say why beside it, from `missing` and `without_figure`, and never compare it with another month. The last month alone has the `entries` of each row; ask for another month to see its. Nothing is changed by it. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The month is not a `YYYY-MM`, or more than 12 months ahead.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function show(ShowPersonalExpensesRequest $request): PersonalOverviewResource
    {
        return PersonalOverviewResource::make(PersonalOverview::of($request->user(), $request->month()));
    }
}
