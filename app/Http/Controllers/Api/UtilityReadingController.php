<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\CostItem;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateUtilityReadingRequest;
use App\Http\Resources\UtilityReadingResource;
use App\Utilities\ElectricityInputs;
use App\Utilities\Events\UtilityReadingSaved;
use App\Utilities\MeteredInputs;
use App\Utilities\ReadingGuard;
use App\Utilities\UtilityCalculator;
use App\Utilities\UtilityKind;
use App\Utilities\UtilityReading;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

#[Group('Utility Readings', "What a utility cost item, such as the electricity or the water, was read at in a month: the month's inputs and the total computed from them.")]
final class UtilityReadingController extends Controller
{
    /**
     * List Utility Readings
     *
     * Returns every reading of a cost item of the caller's household, the latest month first. `month` is the month the cost counts in and `used_month` the month it was used in; they differ when the cost has `paid_month_after`.
     */
    #[PathParameter('item', "The id of a cost item of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The item does not exist in the caller's household.", type: 'array{message: string}')]
    public function index(CostItem $item): AnonymousResourceCollection
    {
        return UtilityReadingResource::collection(
            $item->readings()->orderByDesc('month')->get(),
        );
    }

    /**
     * Save Utility Reading
     *
     * Saves the reading of a utility cost item for a month, `month` being `YYYY-MM`, always the month the cost counts in: when the cost is paid the month after it is used (`paid_month_after`), what was used in November is saved under December. It creates the month's reading, or replaces it when the month already has one, since a reading is the month's input and not a rule. The answer is 201 when created and 200 when replaced. The `inputs` follow the kind of the item: `spot_ore`, `variable_ore`, `markup_ore` (öre per kWh), `kwh` and `grid_fee_minor` for electricity; `unit_price_minor` and `quantity` for a metered supply. Prices and usage are decimal strings. The total is computed from the inputs when the reading is saved and kept as it was. An item that is not a utility, a month of use that has not begun and inputs of the wrong kind are refused.
     */
    #[PathParameter('item', "The id of a cost item of the caller's household.", example: 1)]
    #[PathParameter('month', 'The month the cost counts in, as `YYYY-MM`. For a cost with `paid_month_after` that is the month after the use: what was used in November is saved under December.', example: '2026-08')]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The item does not exist in the caller's household, or the month is not a `YYYY-MM`.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The month is closed, or its reading was made at the same moment.', type: 'array{message: string}')]
    public function update(UpdateUtilityReadingRequest $request, CostItem $item): JsonResponse
    {
        $month = $request->month();
        $kind = $item->utility_kind;

        ReadingGuard::assertWritable($item->household, $month);

        /** @var array<string, mixed> $validated */
        $validated = $request->validated('inputs');
        $inputs = $kind === UtilityKind::Metered ? MeteredInputs::fromArray($validated) : ElectricityInputs::fromArray($validated);
        $total = UtilityCalculator::total($kind ?? UtilityKind::Electricity, $inputs, $item->currency);

        $created = false;

        $reading = DB::transaction(function () use ($item, $month, $inputs, $total, &$created): UtilityReading {
            $reading = $item->readings()->where('month', $month->toDateString())->lockForUpdate()->first();

            if ($reading instanceof UtilityReading) {
                $reading->update(['inputs' => $inputs->toArray(), 'total' => $total]);

                return $reading;
            }

            $created = true;

            return $item->readings()->create(['month' => $month, 'inputs' => $inputs->toArray(), 'total' => $total]);
        });

        event(new UtilityReadingSaved($reading));

        return UtilityReadingResource::make($reading)->response()->setStatusCode($created ? 201 : 200);
    }
}
