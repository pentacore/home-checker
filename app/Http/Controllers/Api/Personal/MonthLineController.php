<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\StorePersonalMonthLineRequest;
use App\Http\Requests\Api\Personal\UpdatePersonalMonthLineRequest;
use App\Http\Resources\PersonalLineResource;
use App\Http\Resources\PersonalMonthResource;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthEditor;
use App\Personal\PersonalMonthLine;
use App\Personal\PersonalMonths;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Personal Month Lines', "What was really paid in an open month of the caller's own, and what is only in that month. Private to the caller.")]
final class MonthLineController extends Controller
{
    /**
     * Add Personal Month Line
     *
     * Adds a line to an open month of the caller's own, `month` being `YYYY-MM`, for something that is in that month only, such as a present: money out or in, in any currency. What comes back every month or year is a payment instead, and an extra payment of a debt has a tool of its own. The answer is the line; its `base` is null when no exchange rate can be had, and the month cannot be closed until it can. It is private to the token's owner. The token needs the `create` and `personal` abilities.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have both the `create` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The month is not a `YYYY-MM`, or the caller has not opened it.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StorePersonalMonthLineRequest $request, CarbonImmutable $month, PersonalMonthEditor $editor): JsonResponse
    {
        $added = $editor->addLine(
            PersonalMonth::openedBy($request->user(), $month),
            $request->string('name')->toString(),
            $request->direction(),
            $request->amount(),
            $request->note(),
            $request->categoryId(),
        );
        $line = array_find(PersonalMonths::showOrFail($request->user(), $month)->lines, fn (PersonalLineView $line): bool => $line->id === $added->id);

        return PersonalLineResource::make($line ?? throw new ModelNotFoundException)->response()->setStatusCode(201);
    }

    /**
     * Update Personal Month Line
     *
     * Sets what was really paid, the note, or the category of a line that was added by itself, on a line of an open month of the caller's own, `month` being `YYYY-MM`. A field left out stays as it is, and null takes the value away, so that the planned amount counts again. `actual_minor` comes with `actual_currency`: that of the line, or the household's as on the bank statement. On the line of a debt it is only the debt's, and what is left of the debt follows, in later open months too; a new amount is refused in a month where nothing is owed on the debt. The category alone can be changed in a closed month too; that of any other line is changed on its payment or debt. A line that is not due any more goes when neither an amount nor a note is left on it. The answer is the month in full, since its figures change too; a figure of null is not known. It is private to the token's owner. The token needs the `update` and `personal` abilities.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[PathParameter('personalLine', "The id of a line of the caller's month.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `update` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The line is not one of that month of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed, and more than the category would change.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is not valid, the line has no category of its own, or the currency is neither that of the line nor of the household, or not that of the debt, or a new amount is given on a debt that has moved or is not owed that month.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdatePersonalMonthLineRequest $request, CarbonImmutable $month, PersonalMonthLine $personalLine, PersonalMonthEditor $editor): PersonalMonthResource
    {
        $editor->changeLine($personalLine, $request->changes());

        return PersonalMonthResource::make(PersonalMonths::showOrFail($request->user(), $month));
    }

    /**
     * Delete Personal Month Line
     *
     * Deletes a line of an open month of the caller's own, `month` being `YYYY-MM`: one that was added to the month by itself, or one that does not count, because its payment is not due that month any more and nothing was paid, or an extra payment of a debt. Any other line belongs to a payment or a debt and is refused (422): enter what was really paid, 0 for nothing, or change the payment or debt. It is private to the token's owner. The token needs the `delete` and `personal` abilities.
     */
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[PathParameter('personalLine', "The id of a line of the caller's month.", type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `delete` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The line is not one of that month of the caller's.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The line belongs to a payment and counts, or to a debt that is due.', type: 'array{message: string}')]
    public function destroy(CarbonImmutable $month, PersonalMonthLine $personalLine, PersonalMonthEditor $editor): Response
    {
        $editor->removeLine($personalLine);

        return response()->noContent();
    }
}
