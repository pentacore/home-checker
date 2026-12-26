<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\CostGroup;
use App\Costs\CostMonth;
use App\Costs\MonthKey;
use App\Costs\MonthLookup;
use App\Costs\MonthView;
use App\Costs\StoredMonthView;
use App\Households\MemberIncome;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ForecastRequest;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\MonthResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The months pages: the opened months, and one month with its lines. They only read; every change on them is a call
 * to the API from the browser. The props are the API's own resources.
 */
final class MonthController extends Controller
{
    use ExplainsMonthProblems;

    /**
     * The months the household has opened, the latest first, as the API lists them.
     */
    #[TypefinderPage(
        component: 'months/Index',
        props: [
            'months' => 'list<'.MonthResource::class.'>',
            'members' => 'list<array{id: int, name: string}>',
            'currentMonth' => 'string',
            'problem' => '?string',
        ],
    )]
    public function index(Request $request): Response
    {
        $household = $request->user()->householdOrFail();

        [$months, $problem] = $this->explained(function () use ($household, $request): array {
            $incomes = MemberIncome::query()->whereIn('user_id', $household->members()->select('id'))->get();
            $views = $household->costMonths()
                ->with(StoredMonthView::RELATIONS)
                ->orderByDesc('month')
                ->get()
                ->map(fn (CostMonth $month): MonthView => StoredMonthView::of($month, $incomes))
                ->all();

            return MonthResource::collection($views)->response($request)->getData(true)['data'];
        });

        return Inertia::render('months/Index', [
            'months' => $months ?? [],
            'members' => $this->membersOf($household),
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'problem' => $problem,
        ]);
    }

    /**
     * One month in full, as the API shows it: stored, or planned from the rules when it is not opened. A month more
     * than the forecast's reach ahead is a 404. `categories` are for the lines made by hand.
     */
    #[TypefinderPage(
        component: 'months/Show',
        props: [
            'monthKey' => 'string',
            'month' => '?'.MonthResource::class,
            'groups' => 'list<array{id: int, name: string}>',
            'members' => 'list<array{id: int, name: string}>',
            'categories' => 'list<'.CategoryResource::class.'>',
            'currentMonth' => 'string',
            'problem' => '?string',
        ],
    )]
    public function show(Request $request, CarbonImmutable $month): Response
    {
        $household = $request->user()->householdOrFail();
        $current = CarbonImmutable::now()->startOfMonth();

        abort_if($month->greaterThan($current->addMonthsNoOverflow(ForecastRequest::MAX_MONTHS)), 404);

        [$shown, $problem] = $this->explained(
            fn (): MonthResource => MonthResource::make(MonthLookup::view($household, $month))->withLines(),
        );

        return Inertia::render('months/Show', [
            'monthKey' => MonthKey::format($month),
            'month' => $shown,
            'groups' => $household->costGroups()->orderBy('name')->get()
                ->map(fn (CostGroup $group): array => ['id' => $group->id, 'name' => $group->name])
                ->values()
                ->all(),
            'members' => $this->membersOf($household),
            'categories' => CategoryResource::collection($household->categories()->get())->response($request)->getData(true)['data'],
            'currentMonth' => MonthKey::format($current),
            'problem' => $problem,
        ]);
    }
}
