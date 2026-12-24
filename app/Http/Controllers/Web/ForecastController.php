<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\Forecast;
use App\Costs\MonthKey;
use App\Costs\MonthLineView;
use App\Costs\MonthStatus;
use App\Costs\MonthView;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ForecastRequest;
use App\Http\Resources\MonthResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The forecast page: the months ahead as the household's rules calculate them, from the current month. It only reads;
 * the props are the API's own resources, read through the same `Forecast` lookup the API uses.
 */
final class ForecastController extends Controller
{
    use ExplainsMonthProblems;
    use ValidatesPageQuery;

    /** The horizons the page offers, in months: one, two and five years, and the sheet's fourteen. */
    public const array HORIZONS = [12, 24, 60, 168];

    /**
     * The months from the current one for `months` (12, 24, 60 or 168; 12 when left out), as `GET /api/v1/forecast`
     * returns them. A `months` that is not one of the choices is dropped by a redirect to the default. A month the
     * household has opened is shown as stored; `estimates` says, for each planned month, how many of its lines are
     * estimated (a utility from its last readings, or one with nothing to go on and counted as zero) or in a foreign
     * currency (converted at today's rate); a month without such lines is not listed.
     */
    #[TypefinderPage(
        component: 'forecast/Index',
        props: [
            'months' => 'list<'.MonthResource::class.'>',
            'estimates' => 'list<array{month: string, estimated: int, no_data: int, foreign: int}>',
            'members' => 'list<array{id: int, name: string}>',
            'from' => 'string',
            'count' => 'int',
            'horizons' => 'list<int>',
            'problem' => '?string',
        ],
    )]
    public function index(Request $request): Response
    {
        $household = $request->user()->householdOrFail();
        $rules = new ForecastRequest()->rules();
        $query = $this->validatedQuery($request, [
            'months' => [...Arr::wrap($rules['months']), Rule::in(self::HORIZONS)],
        ], 'forecast-pages.index');
        $count = is_numeric($query['months'] ?? null) ? (int) $query['months'] : ForecastRequest::DEFAULT_MONTHS;
        $first = CarbonImmutable::now()->startOfMonth();

        [$views, $problem] = $this->explained(fn (): array => Forecast::months($household, $first, $count));

        return Inertia::render('forecast/Index', [
            'months' => $views === null ? [] : MonthResource::collection($views)->response($request)->getData(true)['data'],
            'estimates' => $views === null ? [] : $this->estimates($views, $household->base_currency),
            'members' => $this->membersOf($household),
            'from' => MonthKey::format($first),
            'count' => $count,
            'horizons' => self::HORIZONS,
            'problem' => $problem,
        ]);
    }

    /**
     * The planned months with lines that are estimates, by month.
     *
     * @param  list<MonthView>  $views
     * @return list<array{month: string, estimated: int, no_data: int, foreign: int}>
     */
    private function estimates(array $views, string $baseCurrency): array
    {
        $rows = [];

        foreach ($views as $view) {
            if ($view->status !== MonthStatus::Planned) {
                continue;
            }

            $row = [
                'month' => MonthKey::format($view->month),
                'estimated' => count(array_filter($view->lines, fn (MonthLineView $line): bool => $line->basis === 'estimate')),
                'no_data' => count(array_filter($view->lines, fn (MonthLineView $line): bool => $line->basis === 'no_data')),
                'foreign' => count(array_filter($view->lines, fn (MonthLineView $line): bool => $line->original->currency !== $baseCurrency)),
            ];

            if ($row['estimated'] + $row['no_data'] + $row['foreign'] > 0) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
