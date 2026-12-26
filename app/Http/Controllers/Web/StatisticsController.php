<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\MonthKey;
use App\Households\Household;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ChangesRequest;
use App\Http\Requests\Api\ItemsStatisticsRequest;
use App\Http\Requests\Api\StatisticsRangeRequest;
use App\Http\Requests\Api\YearOverYearRequest;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\Statistics\CategoriesResource;
use App\Http\Resources\Statistics\ChangesResource;
use App\Http\Resources\Statistics\InterestResource;
use App\Http\Resources\Statistics\ItemsResource;
use App\Http\Resources\Statistics\OverviewResource;
use App\Http\Resources\Statistics\UtilitiesResource;
use App\Http\Resources\Statistics\YearOverYearResource;
use App\Http\Rules\StatisticsRules;
use App\Statistics\CategorySeries;
use App\Statistics\ChangesSince;
use App\Statistics\ClosedMonths;
use App\Statistics\HouseholdParties;
use App\Statistics\InterestSeries;
use App\Statistics\ItemSeries;
use App\Statistics\MonthRange;
use App\Statistics\MonthSeries;
use App\Statistics\UtilityTrends;
use App\Statistics\YearOverYear;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The statistics page: one tab at a time over the household's closed months (the categories and the mortgage's interest over others too). It only reads;
 * the props are the statistics API's own resources, and the data of the active tab is the one deferred prop of the
 * response, so a page never carries the tabs it is not showing. The tab, the range, the month to compare with, the year and the
 * group are the query string, validated by the API's own rules: a value the API would refuse is dropped by a redirect.
 */
final class StatisticsController extends Controller
{
    use ValidatesPageQuery;

    /** The tabs, in the order the page shows them. */
    public const array TABS = ['overview', 'categories', 'items', 'changes', 'year-over-year', 'utilities', 'interest'];

    /**
     * The statistics of the household's closed months for one tab: `overview` (the default), `categories`, `items`, `changes`,
     * `year-over-year`, `utilities` or `interest`; any other value is dropped by a redirect. Only the data of the active tab
     * is loaded, as a deferred prop of the same name as the tab (`yearOverYear` for `year-over-year`), the resource the API
     * returns for it. `from` and `to` are the range read as the API resolves it (the 12 latest closed months by default; the
     * interest has its own window around today), null when the household has no closed month and for the tabs that take no
     * range. `since` (changes) is the closed month compared with the latest closed one, by default the first month of the default
     * range; `year` (year over year) the year compared with the one before it, by default the year of the latest closed month;
     * `group` (items) keeps one group, `groups` lists the groups to pick from and `closedMonths` the months `since` can be
     * (changes only), the latest first. `years` lists the years with a closed month (year over year). `hasClosedMonths` says whether
     * the household has closed any month at all. The categories are of the opened months too, over the 12 months up to
     * `currentMonth` by default, and hold what the household shares alone; `categoryNames` are the names and the order of them.
     */
    #[TypefinderPage(
        component: 'statistics/Index',
        props: [
            'tab' => "'overview'|'categories'|'items'|'changes'|'year-over-year'|'utilities'|'interest'",
            'from' => '?string',
            'to' => '?string',
            'since' => '?string',
            'year' => '?int',
            'group' => '?string',
            'groups' => 'list<string>',
            'closedMonths' => 'list<string>',
            'years' => 'list<int>',
            'hasClosedMonths' => 'bool',
            'baseCurrency' => 'string',
            'currentMonth' => 'string',
            'categoryNames' => 'list<'.CategoryResource::class.'>',
            'overview' => OverviewResource::class,
            'categories' => CategoriesResource::class,
            'items' => ItemsResource::class,
            'changes' => '?'.ChangesResource::class,
            'yearOverYear' => YearOverYearResource::class,
            'utilities' => UtilitiesResource::class,
            'interest' => InterestResource::class,
        ],
        optional: ['overview', 'categories', 'items', 'changes', 'yearOverYear', 'utilities', 'interest'],
    )]
    public function index(Request $request): Response
    {
        $household = $request->user()->householdOrFail();
        $query = $this->validatedQuery($request, [
            'tab' => ['sometimes', 'string', Rule::in(self::TABS)],
            'from' => new StatisticsRangeRequest()->rules()['from'],
            'to' => new StatisticsRangeRequest()->rules()['to'],
            'group' => new ItemsStatisticsRequest()->rules()['group'],
            'since' => ['sometimes', ...StatisticsRules::month()],
            'year' => new YearOverYearRequest()->rules()['year'],
        ], 'statistics-pages.index', [
            ...StatisticsRangeRequest::createFrom($request)->after(),
            ...ChangesRequest::createFrom($request)->after(),
        ]);
        $tab = is_string($query['tab'] ?? null) ? $query['tab'] : 'overview';
        $closed = new ClosedMonths($household);
        $from = is_string($query['from'] ?? null) ? MonthKey::parse($query['from']) : null;
        $to = is_string($query['to'] ?? null) ? MonthKey::parse($query['to']) : null;

        $props = [
            'tab' => $tab,
            'from' => null,
            'to' => null,
            'since' => null,
            'year' => null,
            'group' => null,
            'groups' => [],
            'closedMonths' => [],
            'years' => [],
            // The lookups the page itself needs are closures: a deferred reload asks for one prop only, and Inertia does not call
            // the closures of the others, so it does not run their queries again.
            'hasClosedMonths' => fn (): bool => $closed->latest() instanceof CarbonImmutable,
            'baseCurrency' => $household->base_currency,
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'categoryNames' => [],
        ];

        return Inertia::render('statistics/Index', [
            ...$props,
            ...match ($tab) {
                'categories' => $this->categories($request, $household, $from, $to),
                'items' => $this->items($request, $household, $closed, $from, $to, is_string($query['group'] ?? null) ? $query['group'] : null),
                'changes' => $this->changes($request, $household, $closed, is_string($query['since'] ?? null) ? $query['since'] : null),
                'year-over-year' => $this->yearOverYear($household, $closed, is_numeric($query['year'] ?? null) ? (int) $query['year'] : null),
                'utilities' => $this->utilities($request, $household, $closed, $from, $to),
                'interest' => $this->interest($request, $household, $from, $to),
                default => $this->overview($request, $household, $closed, $from, $to),
            },
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(Request $request, Household $household, ClosedMonths $closed, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $range = $this->rangeOf($request, fn (): ?MonthRange => $closed->resolve($from, $to));
        $parties = HouseholdParties::of($household);

        return [
            ...$this->echoed($range),
            'overview' => $this->deferred(fn (): JsonResource => OverviewResource::make([
                'currency' => $household->base_currency,
                'range' => $range,
                'payer_id' => $parties->payerId,
                'overview' => MonthSeries::load($closed, $range, $parties),
            ])),
        ];
    }

    /**
     * What `GET /api/v1/statistics/categories` answers.
     *
     * @return array<string, mixed>
     */
    private function categories(Request $request, Household $household, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $range = $this->rangeOf($request, fn (): MonthRange => CategorySeries::range($from, $to, now()->toImmutable()));

        return [
            ...$this->echoed($range),
            'categoryNames' => fn (): array => CategoryResource::collection($household->categories()->get())->response($request)->getData(true)['data'],
            'categories' => $this->deferred(fn (): JsonResource => CategoriesResource::make([
                'currency' => $household->base_currency,
                'range' => $range,
                'series' => CategorySeries::for($household, $range),
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function items(Request $request, Household $household, ClosedMonths $closed, ?CarbonImmutable $from, ?CarbonImmutable $to, ?string $group): array
    {
        $range = $this->rangeOf($request, fn (): ?MonthRange => $closed->resolve($from, $to));
        $groups = fn (): array => $range instanceof MonthRange
            ? $closed->linesIn($range)->distinct()->orderBy('l.group_name')->pluck('l.group_name')->map(fn (mixed $name): string => (string) $name)->all()
            : [];

        return [
            ...$this->echoed($range),
            'group' => $group,
            'groups' => $groups,
            'items' => $this->deferred(fn (): JsonResource => ItemsResource::make([
                'currency' => $household->base_currency,
                'range' => $range,
                'items' => ItemSeries::load($closed, $range, $group),
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function changes(Request $request, Household $household, ClosedMonths $closed, ?string $since): array
    {
        $months = fn (): array => $closed->months()->orderByDesc('m.month')->selectRaw("to_char(m.month, 'YYYY-MM') as month_key")->pluck('month_key')->map(fn (mixed $key): string => (string) $key)->all();
        $since ??= $this->rangeOf($request, fn (): ?MonthRange => $closed->resolve(null, null))?->fromKey();

        return [
            'since' => $since,
            'closedMonths' => $months,
            'changes' => $this->deferred(fn (): ?JsonResource => $since === null ? null : ChangesResource::make([
                'currency' => $household->base_currency,
                'changes' => ChangesSince::between($closed, MonthKey::parse($since)),
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function yearOverYear(Household $household, ClosedMonths $closed, ?int $year): array
    {
        $loaded = null;
        // Looked up at most once: for the default year here, and reused by the picker of a full visit; with a year asked for, only by the picker.
        $years = function () use ($closed, &$loaded): array {
            return $loaded ??= $closed->months()->selectRaw('distinct extract(year from m.month)::int as year_number')->orderByDesc('year_number')->pluck('year_number')->map(fn (mixed $number): int => (int) $number)->all();
        };
        $year ??= $years()[0] ?? null;

        return [
            'year' => $year,
            'years' => $years,
            'yearOverYear' => $this->deferred(fn (): JsonResource => YearOverYearResource::make([
                'currency' => $household->base_currency,
                'comparison' => YearOverYear::compare($closed, $year),
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function utilities(Request $request, Household $household, ClosedMonths $closed, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $range = $this->rangeOf($request, fn (): ?MonthRange => $closed->resolve($from, $to));

        return [
            ...$this->echoed($range),
            'utilities' => $this->deferred(fn (): JsonResource => UtilitiesResource::make([
                'currency' => $household->base_currency,
                'range' => $range,
                'utilities' => UtilityTrends::load($closed, $range),
            ])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function interest(Request $request, Household $household, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $range = $this->rangeOf($request, fn (): MonthRange => InterestSeries::range($from, $to, now()->toImmutable()));

        return [
            ...$this->echoed($range),
            'interest' => $this->deferred(fn (): JsonResource => InterestResource::make([
                'range' => $range,
                'interest' => InterestSeries::load($household, $range),
            ])),
        ];
    }

    /**
     * The range of a lookup that may refuse it (the longest range is decided there): a redirect without the parameters it names.
     *
     * @param  Closure(): ?MonthRange  $resolve
     */
    private function rangeOf(Request $request, Closure $resolve): ?MonthRange
    {
        return $this->resolvedQuery($request, 'statistics-pages.index', $resolve);
    }

    /**
     * The range the API resolved, as the page's `from` and `to`.
     *
     * @return array{from: string|null, to: string|null}
     */
    private function echoed(?MonthRange $range): array
    {
        return ['from' => $range?->fromKey(), 'to' => $range?->toKey()];
    }

    /**
     * A resource as the API returns it (wrapped in `data`, as every resource prop is), loaded after the page has rendered.
     *
     * @param  Closure(): (JsonResource|null)  $resource
     */
    private function deferred(Closure $resource): mixed
    {
        return Inertia::defer($resource);
    }
}
