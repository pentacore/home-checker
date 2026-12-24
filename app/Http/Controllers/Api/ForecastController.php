<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\Forecast;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ForecastRequest;
use App\Http\Resources\MonthResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Forecast', 'The months ahead as the rules of the household calculate them: what each costs, and what each member transfers to the payer.')]
final class ForecastController extends Controller
{
    /**
     * Get Forecast
     *
     * Returns the caller's household month by month from `from` (`YYYY-MM`, the current month when left out) for `months` months (1 to 240, 12 when left out); the token needs the `read` ability. A month the household has opened is shown as it is stored, `open` or `closed`; every other month is calculated from the cost rules in force then and nothing is stored, its `status` being `planned`. Its `totals` add up the lines, and its `transfers` are what each member who contributes then moves to the payer: a fixed amount, or the sum of their parts less what the fixed amounts take off it, rounded up once to the household's step. A utility with no reading for its month is estimated from the last three before it, or counts zero when there is none; an amount in a foreign currency is converted at today's rate. Lines are left out of this summary. A household without a payer, or with several members who share the costs and one of them without an income in force for a month, cannot be planned and is refused with the reason.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The query is not valid, or the household cannot be planned: the message says what it lacks.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    #[ResponseDoc(503, 'An exchange rate needed for a foreign amount is not available.', type: 'array{message: string}')]
    public function show(ForecastRequest $request): AnonymousResourceCollection
    {
        $months = Forecast::months($request->user()->householdOrFail(), $request->firstMonth(), $request->monthCount());

        return MonthResource::collection($months);
    }
}
