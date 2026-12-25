<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\LineEditor;
use App\Costs\MonthLineView;
use App\Costs\StoredMonthView;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreMonthLineRequest;
use App\Http\Requests\Api\UpdateMonthLineRequest;
use App\Http\Resources\MonthLineResource;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Month Lines', 'The lines of an open month: what each cost came to, what was paid from savings, and the exchange rate it counts at.')]
final class MonthLineController extends Controller
{
    /**
     * Add Month Line
     *
     * Adds a one-off line to an open month of the caller's household, `month` being `YYYY-MM`: a cost that is not one of the recurring ones, such as a present. `amount_minor` is what was paid, in `currency`, and both the planned and the actual amount of the line; `occurred_on` (the first of the month when left out, and within the month) decides the exchange rate when the currency is not the base currency. The line is listed under `cost_group_id` when one is given, else under `Övrigt`. `category_id` is what the cost goes to, one of the household's categories. `from_savings_minor` is the part paid from savings and cannot be above the cost in the base currency. When no exchange rate can be had the line is added unconverted and the month cannot be closed until it is. The token needs the `create` ability.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, or the signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed, or has not been opened yet.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is invalid, or the part from savings is above the cost.', type: 'array{message: string, errors: array<string, list<string>>}')]
    public function store(StoreMonthLineRequest $request, LineEditor $editor): JsonResponse
    {
        $month = CostMonth::openedBy($request->user()->householdOrFail(), $request->month());
        $line = $editor->add($month, $request->line());

        return MonthLineResource::make($this->view($month, $line))->response()->setStatusCode(201);
    }

    /**
     * Update Month Line
     *
     * Changes a line of an open month of the caller's household, `month` being `YYYY-MM`. Only the fields that are sent change. `actual_minor` is what was paid, in the currency of the cost; null returns the line to its planned amount. `from_savings_minor` is the part paid from savings, from 0 to the cost in the base currency. `rate` is an exchange rate typed by hand, a decimal string: the line keeps it however its amount or day changes, and null takes it away and converts at the day's rate again. `occurred_on` is a day within the month and decides the day's rate. `name`, `split_rule` and `category_id`, what the line goes to, can be changed on a one-off line only; a line from the rules keeps the name, split and category of its cost, and is corrected through its actual amount. A `category_id` sent alone changes a one-off line of a closed month too; on a line from the rules an id is refused with 422 in any month. The answer is the line with what it counts, its shares and its basis. The token needs the `update` ability.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[PathParameter('line', "The id of a line of the month, of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The line does not exist in that month of the caller's household, or the month is not a `YYYY-MM`.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed, and something else than the category of a one-off line is sent.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is invalid, a rate is given for a cost in the base currency, a name, split or category is given for a line from the rules (in a closed month too), or the part from savings would be above the cost.', type: 'array{message: string, errors: array<string, list<string>>}')]
    public function update(UpdateMonthLineRequest $request, CarbonImmutable $month, CostMonthLine $line, LineEditor $editor): MonthLineResource
    {
        $updated = $editor->update($line, $request->changes());

        return MonthLineResource::make($this->view($updated->month, $updated));
    }

    /**
     * Delete Month Line
     *
     * Deletes a one-off line of an open month of the caller's household, `month` being `YYYY-MM`. A line from the rules, the import of the sheet or an imported invoice cannot be deleted (422): it is corrected through its actual amount, `actual_minor` of the update, and a cost that has ended leaves its months by itself. The token needs the `delete` ability.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[PathParameter('line', "The id of a line of the month, of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The line does not exist in that month of the caller's household, or the month is not a `YYYY-MM`.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The line is not a one-off line.', type: 'array{message: string, errors: array<string, list<string>>}')]
    public function destroy(CarbonImmutable $month, CostMonthLine $line, LineEditor $editor): Response
    {
        $editor->remove($line);

        return response()->noContent();
    }

    /**
     * The line as it shows in its month, split and counted with the month as it stands now.
     */
    private function view(CostMonth $month, CostMonthLine $line): MonthLineView
    {
        return StoredMonthView::lineOf($month->load(StoredMonthView::RELATIONS), $line);
    }
}
