<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreCostItemVersionRequest;
use App\Http\Resources\CostItemVersionResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

#[Group('Cost Item Versions', 'What a recurring cost costs and how it is split, from a month on. A change is a new version; an old one is never edited.')]
final class CostItemVersionController extends Controller
{
    /**
     * List Cost Item Versions
     *
     * Returns every version of a cost item of the caller's household, the one in force from the latest `valid_from` first.
     */
    #[PathParameter('item', "The id of a cost item of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The item does not exist in the caller's household.", type: 'array{message: string}')]
    public function index(CostItem $item): AnonymousResourceCollection
    {
        return CostItemVersionResource::collection(
            $item->versions()->orderByDesc('valid_from')->orderByDesc('id')->get(),
        );
    }

    /**
     * Add Cost Item Version
     *
     * Adds a version to a cost item of the caller's household, in force from `valid_from`, the first day of a month, until the item's next version. A change of cost or split is a new version; an existing version is never edited, and an item has one version per month. The currency is the item's. A utility item takes no `amount_minor`: its amount comes from readings.
     */
    #[PathParameter('item', "The id of a cost item of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The item does not exist in the caller's household.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'A version for this month was made at the same moment.', type: 'array{message: string}')]
    public function store(StoreCostItemVersionRequest $request, CostItem $item): JsonResponse
    {
        $version = $item->versions()->create([
            'amount_minor' => $request->validated('amount_minor'),
            'currency' => $item->currency,
            'split_rule' => $request->validated('split_rule'),
            'valid_from' => $request->validated('valid_from'),
        ]);

        return CostItemVersionResource::make($version)->response()->setStatusCode(201);
    }

    /**
     * Delete Cost Item Version
     *
     * Deletes a version of a cost item that no month rests on: only a version that starts after the latest stored month of the household can be deleted. The months before it keep their history.
     */
    #[PathParameter('item', "The id of a cost item of the caller's household.", example: 1)]
    #[PathParameter('version', 'The id of a version of that item.', example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The item does not exist in the caller's household, or the version is not one of the item.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'A stored month rests on the version.', type: 'array{message: string}')]
    public function destroy(CostItem $item, CostItemVersion $version): JsonResponse|Response
    {
        if (! $version->isDeletable()) {
            return response()->json(['message' => __('A cost version that a stored month rests on cannot be deleted.')], 409);
        }

        $version->delete();

        return response()->noContent();
    }
}
