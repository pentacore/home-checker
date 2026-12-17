<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\CostGroup;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreCostGroupRequest;
use App\Http\Requests\Api\UpdateCostGroupRequest;
use App\Http\Resources\CostGroupResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

#[Group('Cost Groups', "The headings the household's recurring costs are listed under, such as housing, with the split rule each starts from.")]
final class CostGroupController extends Controller
{
    /**
     * List Cost Groups
     *
     * Returns the cost groups of the caller's household in their list order, lowest `sort_order` first.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return CostGroupResource::collection(
            $request->user()->householdOrFail()->costGroups()->orderBy('sort_order')->orderBy('id')->get(),
        );
    }

    /**
     * Create Cost Group
     *
     * Adds a cost group to the caller's household. Its name is unique in the household; it goes last in the list unless `sort_order` says otherwise.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'A group with this name was made at the same moment.', type: 'array{message: string}')]
    public function store(StoreCostGroupRequest $request): JsonResponse
    {
        $household = $request->user()->householdOrFail();
        $attributes = $request->validated();
        $attributes['sort_order'] ??= (int) $household->costGroups()->max('sort_order') + 1;

        return CostGroupResource::make($household->costGroups()->create($attributes))->response()->setStatusCode(201);
    }

    /**
     * Update Cost Group
     *
     * Changes the cost group fields that are sent: its name, its default split rule and its place in the list. Fields left out stay as they are. The default split rule only applies to rules made afterwards; it does not change an existing one.
     */
    #[PathParameter('group', "The id of a cost group of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The group does not exist in the caller's household.", type: 'array{message: string}')]
    public function update(UpdateCostGroupRequest $request, CostGroup $group): CostGroupResource
    {
        $group->update($request->validated());

        return CostGroupResource::make($group);
    }

    /**
     * Delete Cost Group
     *
     * Deletes a cost group that holds no costs. A group with costs in it cannot be deleted: move or delete the costs first.
     */
    #[PathParameter('group', "The id of a cost group of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The group does not exist in the caller's household.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The group still has costs.', type: 'array{message: string}')]
    public function destroy(CostGroup $group): JsonResponse|Response
    {
        if ($group->items()->exists()) {
            return response()->json(['message' => __('A group with costs in it cannot be deleted.')], 409);
        }

        $group->delete();

        return response()->noContent();
    }
}
