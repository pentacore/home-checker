<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Categories\Category;
use App\Categories\CategoryEditor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreCategoryRequest;
use App\Http\Requests\Api\UpdateCategoryRequest;
use App\Http\Resources\CategoryResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

#[Group('Categories', 'What money goes to, such as food or travel: labels the whole household shares, which change no amount and no split.')]
final class CategoryController extends Controller
{
    /**
     * List Categories
     *
     * Returns the categories of the caller's household: those that can be chosen in their list order, then the removed ones. Contributors can use it too. The token needs the `read` ability.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return CategoryResource::collection($request->user()->householdOrFail()->categories()->get());
    }

    /**
     * Create Category
     *
     * Adds a category to the caller's household, last in the list. When a removed category has the name, whatever its case, that one is brought back as it was, with its id and its name, and is the answer. A household can have 50 categories, the removed ones not counted. The token needs the `create` ability.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The name is invalid or in use, or the household has 50 categories.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreCategoryRequest $request, CategoryEditor $editor): JsonResponse
    {
        $category = $editor->create($request->user()->householdOrFail(), $request->string('name')->toString());

        return CategoryResource::make($category)->response()->setStatusCode(201);
    }

    /**
     * Update Category
     *
     * Renames, moves, removes or brings back a category; only the fields that are sent change, all of them or none. The new name shows on everything that has the category, in earlier months too. A name that another category has is refused, also when that one is removed. The token needs the `update` ability.
     */
    #[PathParameter('category', "The id of a category of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The category does not exist in the caller's household.", type: 'array{message: string}')]
    #[ResponseDoc(422, 'A field is invalid, another category has the name, a removed category is given a position, or the household has 50 categories already.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function update(UpdateCategoryRequest $request, Category $category, CategoryEditor $editor): CategoryResource
    {
        // Brought back first and removed last, so that it has a place in the list while it is moved.
        $changed = DB::transaction(function () use ($request, $category, $editor): Category {
            $current = $request->has('removed') && ! $request->boolean('removed') ? $editor->restore($category) : $category;
            $current = $request->has('name') ? $editor->rename($current, $request->string('name')->toString()) : $current;
            $current = $request->has('position') ? $editor->move($current, $request->integer('position')) : $current;

            return $request->boolean('removed') ? $editor->remove($current) : $current;
        });

        return CategoryResource::make($changed);
    }

    /**
     * Delete Category
     *
     * Removes a category: it can no longer be chosen, and what has it keeps it. It stays in the list, marked as removed, and can be brought back with an update. The token needs the `delete` ability.
     */
    #[PathParameter('category', "The id of a category of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The category does not exist in the caller's household.", type: 'array{message: string}')]
    public function destroy(Category $category, CategoryEditor $editor): Response
    {
        $editor->remove($category);

        return response()->noContent();
    }
}
