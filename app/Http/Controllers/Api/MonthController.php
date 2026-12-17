<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\CostMonth;
use App\Costs\MonthCloser;
use App\Costs\MonthEditor;
use App\Costs\MonthOpener;
use App\Costs\MonthPlanner;
use App\Costs\MonthView;
use App\Costs\StoredMonthView;
use App\Households\MemberIncome;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreMonthRequest;
use App\Http\Requests\Api\UpdateMonthRequest;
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

    /**
     * Update Month
     *
     * Changes what an opened month of the caller's household says about the transfer, `month` being `YYYY-MM`. `transfer_override` is the transfer the partner makes instead of the calculated one, `{amount_minor, reason}`, in the base currency: the reason is required and not blank, the amount from 0 to the month's shared amount, and the calculated transfer stays beside it; null takes the override away. An override is for an open month only. `transfer_received` marks the partner's transfer as received (true) or not (false), and is allowed on a closed month too. The answer is the month in full. The token needs the `update` ability.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, or the signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month has not been opened yet, or an override is asked of a closed month.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The override has no reason, or is below zero or above the shared amount of the month.', type: 'array{message: string, errors: array<string, list<string>>}')]
    public function update(UpdateMonthRequest $request, CarbonImmutable $month, MonthEditor $editor): MonthResource
    {
        $stored = CostMonth::openedBy($request->user()->householdOrFail(), $month);

        return $this->shown($editor->update($stored, $request->changes()));
    }

    /**
     * Close Month
     *
     * Closes an open month of the caller's household, `month` being `YYYY-MM`, and freezes it: every line that still waits for its exchange rate is converted first, and the month is refused (422) with the lines named if a rate cannot be had, or if a line takes more from savings than it costs, or if the transfer set by hand is above the shared amount. Then each line's partner ratio and part, the month's shared total and the calculated transfer are fixed, so that nothing changes when incomes, cost rules or the rounding step change later. A closed month answers 409 to every change but marking the transfer as received, until it is reopened. The answer is the month in full. The token needs the `update` ability.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, or the signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month has not been opened yet, or is closed already, or was closed at the same moment.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A rate is unavailable, savings are above a cost, the transfer set by hand is above the shared amount, or a member has no income in force for the month: the message says which.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function close(Request $request, CarbonImmutable $month, MonthCloser $closer): MonthResource
    {
        $stored = CostMonth::openedBy($request->user()->householdOrFail(), $month);

        return $this->shown($closer->close($stored, $request->user()));
    }

    /**
     * Reopen Month
     *
     * Reopens a closed month of the caller's household, `month` being `YYYY-MM`, so that its lines can be changed again. The frozen figures are cleared and worked out once more when the month is closed again; the exchange rates of the lines, the transfer override and whether the transfer was received stay. The change is recorded with who made it. The answer is the month in full. The token needs the `update` ability.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, or the signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month has not been opened yet, or is open already.', type: 'array{message: string}')]
    public function reopen(Request $request, CarbonImmutable $month, MonthCloser $closer): MonthResource
    {
        $stored = CostMonth::openedBy($request->user()->householdOrFail(), $month);

        return $this->shown($closer->reopen($stored));
    }

    /**
     * A stored month in full, as it is shown.
     */
    private function shown(CostMonth $month): MonthResource
    {
        return MonthResource::make(StoredMonthView::of($month))->withLines();
    }
}
