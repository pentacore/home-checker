<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Costs\Exceptions\MonthIsClosed;
use App\Costs\MonthStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\ClosePersonalMonthRequest;
use App\Http\Requests\Api\Personal\StorePersonalMonthRequest;
use App\Http\Requests\Api\Personal\UpdatePersonalMonthRequest;
use App\Http\Resources\PersonalMonthResource;
use App\Http\Resources\PersonalMonthSummaryResource;
use App\Money\Money;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonths;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Personal Months', "The caller's own months: what comes in, what goes out and what is left. Private to the caller.")]
final class MonthController extends Controller
{
    /**
     * List Personal Months
     *
     * Returns the caller's own months, the latest first, each with its `status`: `open` and `closed` ones, and as `planned` those that are not opened yet and can be, which are the current month and those missed since the first the caller opened. Ask for a month to see its figures, and for the coming months to see those after the current one. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return PersonalMonthSummaryResource::collection(PersonalMonths::listed($request->user()));
    }

    /**
     * Open Personal Month
     *
     * Opens a month of the caller's own, `month` being `YYYY-MM`, with a line for every payment that falls due in it, so that what was really paid can be entered. Only the current month can be opened, or one missed since the first the caller opened; after the first one the current month also opens by itself. A month that is opened already is answered as it is (200). The answer is the month in full, where a figure of null is not known yet. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The month is not a `YYYY-MM`, or cannot be opened: the message says why.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalMonthRequest $request, PersonalMonthEditor $editor): JsonResponse
    {
        $opened = $editor->open($request->user(), $request->month());

        return PersonalMonthResource::make(PersonalMonths::showOrFail($request->user(), $opened->month))
            ->response()
            ->setStatusCode($opened->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Show Personal Month
     *
     * Returns one month of the caller's own in full, `month` being `YYYY-MM`: the pay, the caller's part of the household's costs, the lines, what was spent in it (`expenses`, with what is still to come of it in `upcoming`), what was lent and paid back in the ledger (`moves`), and what is `left` after all of it, once as things fall due and once (`spread`) with every recurring payment counted by its monthly part. A null in `left`, `spread` or an amount means that it is not known, because the household's month is not ready, an exchange rate is missing or no pay is entered: it is not zero. What a card paid is in `on_card` and not in `left`, since it leaves with the bill. With `counts_ledger` false the month was opened before the ledger counted, and nothing of the ledger is in it: say so with the figures. A month that can be opened is calculated and not stored, with the `status` `planned`. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, is neither opened nor can be, or the signed-in person belongs to no household.', type: 'array{message: string}')]
    public function show(Request $request, CarbonImmutable $month): PersonalMonthResource
    {
        return PersonalMonthResource::make(PersonalMonths::showOrFail($request->user(), $month));
    }

    /**
     * Update Personal Month
     *
     * Sets what the caller was really paid in an open month of their own, `month` being `YYYY-MM`, in the household's base currency; null takes it away, so that the planned pay counts again, and left out it stays. The answer is the month in full, where a figure of null is not known. It is private to the token's owner. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, or the caller has not opened it.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The amount is not valid.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdatePersonalMonthRequest $request, CarbonImmutable $month, PersonalMonthEditor $editor): PersonalMonthResource
    {
        $stored = PersonalMonth::openedBy($request->user(), $month);

        // Refused with nothing sent too, as a line of a closed month is.
        throw_if($stored->status === MonthStatus::Closed, MonthIsClosed::for($stored->month));

        if ($request->has('pay_actual_minor')) {
            $actual = $request->input('pay_actual_minor') === null ? null : Money::of($request->integer('pay_actual_minor'), $stored->base_currency);
            $editor->setPayActual($stored, $actual);
        }

        return PersonalMonthResource::make(PersonalMonths::showOrFail($request->user(), $month));
    }

    /**
     * Close Personal Month
     *
     * Closes an open month of the caller's own, `month` being `YYYY-MM`, and freezes its lines, the pay, the household's part, what was spent, what the ledger moved and both figures. It is refused (422) while the household's part or an exchange rate is not known. When the household's month is still open or not opened, its part can change, and expenses still to come in the month would count as paid: either is refused too until `confirmed` is true, so ask the owner first, naming what the message says. Afterwards an expense of the month can only change its category. The answer is the month in full. It is private to the token's owner. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, or the caller has not opened it.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed already.', type: 'array{message: string}')]
    #[ResponseDoc(422, "The household's part or a rate is not known, or the part can still change or expenses are still to come and that is not confirmed: the message says which.", type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function close(ClosePersonalMonthRequest $request, CarbonImmutable $month, PersonalMonthEditor $editor): PersonalMonthResource
    {
        $editor->close(PersonalMonth::openedBy($request->user(), $month), $request->boolean('confirmed'));

        return PersonalMonthResource::make(PersonalMonths::showOrFail($request->user(), $month));
    }

    /**
     * Reopen Personal Month
     *
     * Opens a closed month of the caller's own again, `month` being `YYYY-MM`. What it froze is dropped and calculated anew, and its lines catch up with the payments; what was typed stays. The answer is the month in full, where a figure of null is not known. It is private to the token's owner. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, or the caller has not opened it.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is open already.', type: 'array{message: string}')]
    public function reopen(Request $request, CarbonImmutable $month, PersonalMonthEditor $editor): PersonalMonthResource
    {
        $editor->reopen(PersonalMonth::openedBy($request->user(), $month));

        return PersonalMonthResource::make(PersonalMonths::showOrFail($request->user(), $month));
    }

    /**
     * List Coming Personal Months
     *
     * Returns the 12 months after the current one for the caller, the nearest first, each in full: calculated from the payments, the pay, the household's plan and the expenses entered ahead, and stored nowhere. Use it to see expensive months in time. A null in `left`, `spread` or an amount means that it is not known, not that it is zero. It is private to the token's owner. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function coming(Request $request): AnonymousResourceCollection
    {
        return PersonalMonthResource::collection(PersonalMonths::coming($request->user()));
    }
}
