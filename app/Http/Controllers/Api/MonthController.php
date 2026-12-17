<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\CostMonth;
use App\Costs\MonthOpener;
use App\Costs\MonthPlanner;
use App\Costs\MonthView;
use App\Costs\StoredMonthView;
use App\Households\MemberIncome;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreMonthRequest;
use App\Http\Resources\MonthResource;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Months', "The household's months: planned from the cost rules, opened so amounts can be entered, and closed when they are settled.")]
final class MonthController extends Controller
{
    /**
     * List Months
     *
     * Returns the months the caller's household has opened, the latest first, as a summary: each month's `status` (`open` or `closed`), its `totals` and its `transfer`, which is what the partner moves; the lines are left out, ask for a month to see them. Months still to come are not listed: see the forecast for them. The token needs the `read` ability.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'An open month splits by income and a member has no income in force for it: the message says which.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $household = $request->user()->householdOrFail();
        $incomes = MemberIncome::query()->whereIn('user_id', $household->members()->select('id'))->get();

        return MonthResource::collection(
            $household->costMonths()
                ->with(['payer', 'partner', 'lines.item'])
                ->orderByDesc('month')
                ->get()
                ->map(fn (CostMonth $month): MonthView => StoredMonthView::of($month, $incomes))
                ->all(),
        );
    }

    /**
     * Show Month
     *
     * Returns one month of the caller's household in full, `month` being `YYYY-MM`, with its lines, their split, its totals and its transfer. A month the household has opened is shown as it is stored. Any other month is calculated from the cost rules in force then and nothing is stored: its `status` is `planned` and its lines have no id. A utility with no reading for its month is estimated from the last three before it, and an amount in a foreign currency is converted at today's rate. The token needs the `read` ability.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, or the signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A month that is only planned cannot be planned, or an open month cannot be split: the message says what the household lacks.', type: 'array{message: string}')]
    #[ResponseDoc(503, 'An exchange rate needed for a foreign amount of a planned month is not available.', type: 'array{message: string}')]
    public function show(Request $request, CarbonImmutable $month): MonthResource
    {
        $household = $request->user()->householdOrFail();
        $stored = $household->costMonths()
            ->with(['payer', 'partner', 'lines.item'])
            ->where('month', $month->toDateString())
            ->first();

        return MonthResource::make(
            $stored instanceof CostMonth
                ? StoredMonthView::of($stored)
                : MonthView::fromPlanned(MonthPlanner::for($household)->plan($month)),
        )->withLines();
    }

    /**
     * Open Month
     *
     * Opens a month of the caller's household, `month` being `YYYY-MM`: it is stored with a line for every cost the rules make in it, each at its planned amount, so amounts can be entered. A utility that has a reading for the month takes it as its amount. The month records who pays and who transfers as of now. Only the current month and earlier ones can be opened, once each; a month also opens by itself on the 1st. The token needs the `create` ability.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month has already been opened, or was opened at the same moment.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The month is not a `YYYY-MM`, has not begun, or the household cannot be planned: the message says what it lacks.', type: 'array{message: string}')]
    public function store(StoreMonthRequest $request, MonthOpener $opener): JsonResponse
    {
        $month = $opener->open($request->user()->householdOrFail(), $request->month());

        return MonthResource::make(StoredMonthView::of($month->load(['payer', 'partner', 'lines.item'])))
            ->withLines()
            ->response()
            ->setStatusCode(201);
    }
}
