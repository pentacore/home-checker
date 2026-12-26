<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\CostItemVersion;
use App\Costs\MonthKey;
use App\Costs\RuleBook;
use App\Costs\SplitRule;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\CostGroupResource;
use App\Http\Resources\CostItemResource;
use App\Http\Resources\CostItemVersionResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The costs page: the household's cost groups with their recurring costs, each with its versions. It only reads;
 * every change on it is a call to the API from the browser. The props are the API's own resources.
 */
final class CostController extends Controller
{
    /**
     * The groups, and every item with the version in force this month (`current`, null before its first version and
     * after its `last_month`) and all its versions, the latest `valid_from` first. `categories` are the names of theirs, and what a new one can have.
     */
    #[TypefinderPage(
        component: 'costs/Index',
        props: [
            'groups' => 'list<'.CostGroupResource::class.'>',
            'items' => 'list<'.CostItemResource::class.'&array{current: ?'.CostItemVersionResource::class.', versions: list<'.CostItemVersionResource::class.'>}>',
            'categories' => 'list<'.CategoryResource::class.'>',
            'splitRules' => 'list<'.SplitRule::class.'>',
            'currentMonth' => 'string',
            'baseCurrency' => 'string',
        ],
    )]
    public function index(Request $request): Response
    {
        $household = $request->user()->householdOrFail();
        $current = CarbonImmutable::now()->startOfMonth();
        $rules = RuleBook::forHousehold($household);

        $groups = $household->costGroups()->orderBy('sort_order')->orderBy('id')->get();
        $items = $household->costItems()
            ->with(['versions' => fn ($versions) => $versions->orderByDesc('valid_from')->orderByDesc('id')])
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $rows = CostItemResource::collection($items)->response($request)->getData(true)['data'];

        foreach ($items->values() as $index => $item) {
            $inForce = $rules->versionFor($item, $current);

            $rows[$index]['current'] = $inForce instanceof CostItemVersion
                ? CostItemVersionResource::make($inForce)->response($request)->getData(true)['data']
                : null;
        }

        return Inertia::render('costs/Index', [
            'groups' => CostGroupResource::collection($groups)->response($request)->getData(true)['data'],
            'items' => $rows,
            'categories' => CategoryResource::collection($household->categories()->get())->response($request)->getData(true)['data'],
            'splitRules' => array_map(static fn (SplitRule $rule): string => $rule->value, SplitRule::cases()),
            'currentMonth' => MonthKey::format($current),
            'baseCurrency' => $household->base_currency,
        ]);
    }
}
