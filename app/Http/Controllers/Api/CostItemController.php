<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\CostItem;
use App\Households\Household;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreCostItemRequest;
use App\Http\Requests\Api\UpdateCostItemRequest;
use App\Http\Resources\CostItemResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

#[Group('Cost Items', "The household's recurring costs, such as the rent or the electricity. The amounts come as versions; an item says what the cost is.")]
final class CostItemController extends Controller
{
    /**
     * List Cost Items
     *
     * Returns every cost item of the caller's household by name, including those that have ended (`last_month` set).
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return CostItemResource::collection(
            $request->user()->householdOrFail()->costItems()->orderBy('name')->orderBy('id')->get(),
        );
    }

    /**
     * Show Cost Item
     *
     * Returns one cost item of the caller's household.
     */
    #[PathParameter('item', "The id of a cost item of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The item does not exist in the caller's household.", type: 'array{message: string}')]
    public function show(CostItem $item): CostItemResource
    {
        return CostItemResource::make($item);
    }

    /**
     * Create Cost Item
     *
     * Adds a recurring cost to a group of the caller's household, together with its first version: `amount_minor`, `split_rule` (the group's default split rule when left out) and `valid_from`, the first day of a month. Its name is unique in the household. A `metered` utility needs a `utility_unit` such as `m³`; no other cost may have one. A utility takes no `amount_minor`: its amount comes from readings; `paid_month_after` says that it is paid the month after it is used. `category_id` is what the cost goes to, one of the household's categories. The currency and the utility kind cannot be changed afterwards.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'An item with this name was made at the same moment.', type: 'array{message: string}')]
    public function store(StoreCostItemRequest $request): JsonResponse
    {
        $attributes = $request->validated();

        $item = DB::transaction(function () use ($request, $attributes): CostItem {
            $item = $request->user()->householdOrFail()->costItems()->create(
                Arr::except($attributes, ['amount_minor', 'split_rule', 'valid_from']),
            );

            $item->versions()->create([
                'amount_minor' => $attributes['amount_minor'] ?? null,
                'currency' => $item->currency,
                'split_rule' => $attributes['split_rule'] ?? $item->group->default_split_rule,
                'valid_from' => $attributes['valid_from'],
            ]);

            return $item->load('versions');
        });

        return CostItemResource::make($item)->response()->setStatusCode(201);
    }

    /**
     * Update Cost Item
     *
     * Changes the cost item fields that are sent: its name, its group, `paid_month_after`, whether a utility is paid the month after it is used (what counts in December was used in November; it changes the month the use is shown in and no amount), `last_month`, the first day of the last month it makes a line in (null takes the end away), and `mortgage_id`, the id of the household's mortgage, which makes the cost the Loan line: in every month the mortgage has data for, its planned amount is the mortgage's baseline payment (the interest plus the amortisation of all parts), and a bank actual for every active part sets the open month's line. Before the mortgage starts and after it is paid off the cost's own versions plan the amount. A null `mortgage_id` unlinks it and the versions plan every month again; linking or unlinking changes no version, only the planned amounts of open months without an actual, never a closed month or a line that has an actual. The cost must not be a utility and must be in the household's base currency, and a mortgage has one Loan line. `category_id` is what the cost goes to, in every month it has a line in, earlier and closed ones too, and changes no amount; null takes it away. The currency and the utility kind cannot be changed.
     */
    #[PathParameter('item', "The id of a cost item of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The item does not exist in the caller's household.", type: 'array{message: string}')]
    public function update(UpdateCostItemRequest $request, CostItem $item): CostItemResource
    {
        $item->update($request->validated());

        return CostItemResource::make($item);
    }

    /**
     * Delete Cost Item
     *
     * Deletes a cost item that no month has a line of. An item that has month lines cannot be deleted, because the month keeps its history: give it a `last_month` instead.
     */
    #[PathParameter('item', "The id of a cost item of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The item does not exist in the caller's household.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'A month has a line of the item.', type: 'array{message: string}')]
    public function destroy(CostItem $item): JsonResponse|Response
    {
        if ($item->hasMonthLines()) {
            return response()->json(['message' => __('A cost with month lines cannot be deleted.')], 409);
        }

        // One transaction: the item's versions are deleted through their model first and go with it or not at all. The
        // household's row is locked first (DECISIONS.md, "Lock order"): a version delete holds it while it waits for the
        // same version row.
        DB::transaction(function () use ($item): void {
            Household::lockForWrites($item->household_id);
            $item->delete();
        });

        return response()->noContent();
    }
}
