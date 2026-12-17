<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\Events\CostRulesChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateMortgageActualRequest;
use App\Http\Resources\MortgageActualResource;
use App\Mortgage\Events\MortgageActualSaved;
use App\Mortgage\MortgageActual;
use App\Mortgage\MortgagePart;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

#[Group('Mortgage Actuals', 'What the bank reported for a loan part in a month: the interest and the amortisation paid. An actual replaces the calculated figures of its month, and the balance carries on from it.')]
final class MortgageActualController extends Controller
{
    /**
     * List Mortgage Actuals
     *
     * Returns every actual of a loan part of the caller's mortgage, the latest month first.
     */
    #[PathParameter('part', "The id of a part of the caller's mortgage.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The part does not exist in the caller's mortgage.", type: 'array{message: string}')]
    public function index(MortgagePart $part): AnonymousResourceCollection
    {
        $part->load('mortgage.household');

        return MortgageActualResource::collection(
            $part->actuals()->get()->each(fn (MortgageActual $actual) => $actual->setRelation('part', $part)),
        );
    }

    /**
     * Save Mortgage Actual
     *
     * Saves what the bank reported for a loan part in a month, `month` being `YYYY-MM`: `interest_minor` and `amortisation_minor` in minor units of the household's base currency, and an optional `note`. It creates the month's actual (201) or replaces it (200). The month is from the part's opening month to the current month. The actual replaces the calculated interest and amortisation of that month in every projection and the balance carries on from it, so the Loan line (the cost linked to the mortgage) of the open months from this month on is planned again; when every part that is active in the month has an actual, the Loan line of that open month counts their sum as paid (the line's actual), and a later correction of an actual moves it again. A line whose actual a person typed, or an invoice set, is never changed, and neither is a closed month's stored line: saving or replacing an actual for a closed month changes the mortgage data only. An actual for a month in which the projection has no row for that part (before the part's opening month is rejected, but for example after the part was paid off) is stored and has no effect on any month. The token needs the `update` ability.
     */
    #[PathParameter('part', "The id of a part of the caller's mortgage.", example: 1)]
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-08')]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The part does not exist in the caller's mortgage, or the month is not a `YYYY-MM`.", type: 'array{message: string}')]
    public function update(UpdateMortgageActualRequest $request, MortgagePart $part): JsonResponse
    {
        $month = $request->month();
        $created = false;

        $actual = DB::transaction(function () use ($request, $part, $month, &$created): MortgageActual {
            // The part is locked, so two requests for one month run one after the other (the second replaces the first), and a
            // part cannot be deleted under an actual that is being made.
            $locked = MortgagePart::query()->whereKey($part->id)->lockForUpdate()->firstOrFail();
            $values = [
                'interest_minor' => $request->integer('interest_minor'),
                'amortisation_minor' => $request->integer('amortisation_minor'),
                'note' => $request->validated('note'),
            ];
            $existing = $locked->actuals()->where('month', $month->toDateString())->first();

            if ($existing instanceof MortgageActual) {
                $existing->update($values);

                return $existing;
            }

            $created = true;

            return $locked->actuals()->create(['month' => $month, ...$values]);
        });

        event(new MortgageActualSaved($actual));

        return MortgageActualResource::make($actual->setRelation('part', $part->load('mortgage.household')))->response()->setStatusCode($created ? 201 : 200);
    }

    /**
     * Delete Mortgage Actual
     *
     * Deletes the actual of a loan part for a month, `month` being `YYYY-MM`: the projection calculates that month again, and the Loan line of the open months from it on is planned again. A line that counts the bank's sum as paid goes back to its plan when not every part has an actual for the month any more; a line with an actual a person typed or an invoice set keeps it. The token needs the `delete` ability.
     */
    #[PathParameter('part', "The id of a part of the caller's mortgage.", example: 1)]
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-08')]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The part does not exist in the caller's mortgage, the month is not a `YYYY-MM`, or the part has no actual for it.", type: 'array{message: string}')]
    public function destroy(MortgagePart $part, CarbonImmutable $month): Response
    {
        DB::transaction(function () use ($part, $month): void {
            $locked = MortgagePart::query()->whereKey($part->id)->lockForUpdate()->firstOrFail();

            $locked->actuals()->where('month', $month->toDateString())->firstOrFail()->delete();
        });

        // The balance of every later month rested on the actual: the open months from this one on plan again.
        event(new CostRulesChanged($part->owningHousehold(), $month));

        return response()->noContent();
    }
}
