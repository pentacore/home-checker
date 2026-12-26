<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Settings;

use App\Categories\Category;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The page for the household's categories. It only reads: every change on it is a call to the API from the browser.
 */
final class CategoryController extends Controller
{
    /**
     * The categories in their order, the removed ones last, as the API lists them. `limit` is how many can be in use, and
     * `nameLength` how many characters a name can have.
     */
    #[TypefinderPage(
        component: 'settings/Categories',
        props: [
            'categories' => 'list<'.CategoryResource::class.'>',
            'limit' => 'int',
            'nameLength' => 'int',
        ],
    )]
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Categories', [
            'categories' => CategoryResource::collection($request->user()->householdOrFail()->categories()->get())->response($request)->getData(true)['data'],
            'limit' => Category::LIMIT,
            'nameLength' => Category::NAME_MAX_LENGTH,
        ]);
    }
}
