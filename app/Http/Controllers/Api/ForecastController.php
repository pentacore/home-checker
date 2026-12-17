<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\CostMonth;
use App\Costs\MonthPlanner;
use App\Costs\MonthView;
use App\Costs\StoredMonthView;
use App\Households\MemberIncome;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ForecastRequest;
use App\Http\Resources\MonthResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Forecast', 'The months ahead as the rules of the household calculate them: what each costs, and what the partner transfers.')]
final class ForecastController extends Controller
{
    /**
     * Get Forecast
     *
     * Returns the caller's household month by month from `from` (`YYYY-MM`, the current month when left out) for `months` months (1 to 240, 12 when left out); the token needs the `read` ability. A month the household has opened is shown as it is stored, `open` or `closed`; every other month is calculated from the cost rules in force then and nothing is stored, its `status` being `planned`. Its `totals` add up the lines, and its `transfer` is what the partner moves, the sum of the partner's parts rounded up once to the household's step. A utility with no reading for its month is estimated from the last three before it, or counts zero when there is none; an amount in a foreign currency is converted at today's rate. Lines are left out of this summary. A household without a payer or without exactly two members, or a member without an income in force for a month, cannot be planned and is refused with the reason.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The query is not valid, or the household cannot be planned: the message says what it lacks.', type: 'array{message: string}')]
    #[ResponseDoc(503, 'An exchange rate needed for a foreign amount is not available.', type: 'array{message: string}')]
    public function show(ForecastRequest $request): AnonymousResourceCollection
    {
        $household = $request->user()->householdOrFail();
        $first = $request->firstMonth();
        $last = $first->addMonthsNoOverflow($request->monthCount() - 1);

        // The months the household has opened stand in for the planned ones; only the others are planned, and the
        // household need only be ready for planning when there is one.
        $stored = $household->costMonths()
            ->with(['payer', 'partner', 'lines.item'])
            ->whereBetween('month', [$first->toDateString(), $last->toDateString()])
            ->get()
            ->keyBy(fn (CostMonth $month): string => $month->month->toDateString());
        $incomes = $stored->isEmpty() ? null : MemberIncome::query()->whereIn('user_id', $household->members()->select('id'))->get();
        $planner = null;
        $months = [];

        foreach (range(0, $request->monthCount() - 1) as $offset) {
            $month = $first->addMonthsNoOverflow($offset);
            $storedMonth = $stored->get($month->toDateString());

            if ($storedMonth instanceof CostMonth) {
                $months[] = StoredMonthView::of($storedMonth, $incomes);

                continue;
            }

            $planner ??= MonthPlanner::for($household);
            $months[] = MonthView::fromPlanned($planner->plan($month));
        }

        return MonthResource::collection($months);
    }
}
