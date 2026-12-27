<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\CostItem;
use App\Costs\MonthAmounts;
use App\Costs\MonthKey;
use App\Http\Controllers\Controller;
use App\Http\Resources\AmortisationRuleResource;
use App\Http\Resources\AmortisationStatusResource;
use App\Http\Resources\CostItemResource;
use App\Http\Resources\MoneyResource;
use App\Http\Resources\MortgageResource;
use App\Http\Resources\MortgageScenarioResource;
use App\Http\Resources\PropertyResource;
use App\Http\Resources\PropertyValuationResource;
use App\Money\Money;
use App\Mortgage\AmortisationAdvisor;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePayments;
use App\Mortgage\MortgageProjector;
use App\Mortgage\Projection;
use App\Mortgage\Property;
use App\Mortgage\YearlyTotals;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The mortgage page: the home with its valuations, the loan parts with their terms, the amortisation requirement, the
 * scenarios, the baseline by year and the Loan line. It only reads; every change on it is a call to the API from the
 * browser, and the months of a projection (and the bank's actuals of a part) are fetched from the API when they are asked
 * for, so a hundred years never ride along with the page. The props are the API's own resources.
 */
final class MortgageController extends Controller
{
    /**
     * Everything the page shows, for the household's own home and mortgage; `property`, `mortgage`, `amortisation`,
     * `projection` and `loanLine` are null before they exist, which the page answers with the steps to make them. `rules`
     * are the amortisation rows of the household (every generation), the latest day first. `projection` is the baseline
     * added up by calendar year (`years`), its payoff month and total interest. `remaining` is what the baseline has left to pay
     * at the start of this month, in all and on each part that has opened. `costItems` are the household's fixed
     * costs in its base currency that can be the Loan line; `loanLine.item` is the one linked to the mortgage and
     * `planned_this_month` what this month plans it at from the mortgage, decided as the month decides it (`MonthAmounts`):
     * null when the month does not plan it from the mortgage (the cost is not in the base currency, has no version in force,
     * or the mortgage has no payment this month). With no linked cost it is what the baseline pays this month. `today` is the
     * server's date, `currentMonth` its month.
     */
    #[TypefinderPage(
        component: 'mortgage/Index',
        props: [
            'property' => '?'.PropertyResource::class,
            'valuations' => 'list<'.PropertyValuationResource::class.'>',
            'mortgage' => '?'.MortgageResource::class,
            'scenarios' => 'list<'.MortgageScenarioResource::class.'>',
            'amortisation' => '?'.AmortisationStatusResource::class,
            'rules' => 'list<'.AmortisationRuleResource::class.'>',
            'projection' => '?array{scenario: array{id: ?int, name: string}, currency: string, years: list<array{year: int, months: int, balance_start: '.MoneyResource::class.', interest: '.MoneyResource::class.', amortisation: '.MoneyResource::class.', lump_sum: '.MoneyResource::class.', paid: '.MoneyResource::class.', balance_end: '.MoneyResource::class.'}>, payoff_month: ?string, total_interest: '.MoneyResource::class.'}',
            'remaining' => '?array{total: '.MoneyResource::class.', parts: list<array{part_id: int, balance: '.MoneyResource::class.'}>}',
            'loanLine' => '?array{item: ?'.CostItemResource::class.', planned_this_month: ?'.MoneyResource::class.'}',
            'costItems' => 'list<'.CostItemResource::class.'>',
            'today' => 'string',
            'currentMonth' => 'string',
            'baseCurrency' => 'string',
        ],
    )]
    public function index(Request $request, AmortisationAdvisor $advisor): Response
    {
        $household = $request->user()->householdOrFail();
        $today = CarbonImmutable::today();
        $property = $household->property()->first();
        $mortgage = $household->mortgage()->first();
        $props = [
            'property' => $property instanceof Property ? PropertyResource::make($property) : null,
            'valuations' => $property instanceof Property
                ? PropertyValuationResource::collection($property->valuations()->latest('valued_on')->orderByDesc('id')->get())->response($request)->getData(true)['data']
                : [],
            'rules' => AmortisationRuleResource::collection($household->amortisationRules()->get())->response($request)->getData(true)['data'],
            'today' => $today->toDateString(),
            'currentMonth' => MonthKey::format($today->startOfMonth()),
            'baseCurrency' => $household->base_currency,
        ];

        if (! $mortgage instanceof Mortgage) {
            return Inertia::render('mortgage/Index', [
                ...$props,
                'mortgage' => null,
                'scenarios' => [],
                'amortisation' => null,
                'projection' => null,
                'remaining' => null,
                'loanLine' => null,
                'costItems' => [],
            ]);
        }

        $projector = MortgageProjector::for($mortgage);
        $baseline = $projector->baseline();
        $projection = $projector->project($baseline);
        $linked = $household->costItems()->where('mortgage_id', $mortgage->id)->first();
        $payments = MortgagePayments::fromProjection($projection);
        $planned = $linked instanceof CostItem ? MonthAmounts::for($household, $payments)->forItem($linked, $today) : null;
        $items = $household->costItems()
            ->whereNull('utility_kind')
            ->where(fn ($query) => $query->where('currency', $household->base_currency)->orWhere('mortgage_id', $mortgage->id))
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return Inertia::render('mortgage/Index', [
            ...$props,
            'mortgage' => MortgageResource::make($mortgage->withPartsAndTerms()),
            'scenarios' => MortgageScenarioResource::collection($mortgage->scenarios()->get())->response($request)->getData(true)['data'],
            'amortisation' => AmortisationStatusResource::make($advisor->status($mortgage, $today)),
            'projection' => $this->yearly($request, $baseline->id, $baseline->name, $projection),
            'remaining' => $this->remaining($request, $projection, $today),
            'loanLine' => [
                'item' => $linked instanceof CostItem ? CostItemResource::make($linked)->response($request)->getData(true)['data'] : null,
                'planned_this_month' => $this->money($request, match (true) {
                    ! $linked instanceof CostItem => $payments->plannedIn($today),
                    $planned?->basis === 'mortgage' => $planned->original,
                    default => null,
                }),
            ],
            'costItems' => CostItemResource::collection($items)->response($request)->getData(true)['data'],
        ]);
    }

    /**
     * The baseline added up by year, as the page shows it.
     *
     * @return array{scenario: array{id: int|null, name: string}, currency: string, years: list<array<string, mixed>>, payoff_month: string|null, total_interest: array<string, mixed>|null}
     */
    private function yearly(Request $request, ?int $scenarioId, string $scenarioName, Projection $projection): array
    {
        $payoff = $projection->payoffMonth();

        return [
            'scenario' => ['id' => $scenarioId, 'name' => $scenarioName],
            'currency' => $projection->currency,
            'years' => array_map(fn (array $year): array => [
                'year' => $year['year'],
                'months' => $year['months'],
                'balance_start' => $this->money($request, $year['balance_start']),
                'interest' => $this->money($request, $year['interest']),
                'amortisation' => $this->money($request, $year['amortisation']),
                'lump_sum' => $this->money($request, $year['lump_sum']),
                'paid' => $this->money($request, $year['paid']),
                'balance_end' => $this->money($request, $year['balance_end']),
            ], YearlyTotals::of($projection)),
            'payoff_month' => $payoff instanceof CarbonImmutable ? MonthKey::format($payoff) : null,
            'total_interest' => $this->money($request, $projection->totalInterest()),
        ];
    }

    /**
     * What is left to pay at the start of this month: the total, which is the credit the amortisation requirement counts, and
     * the balance of each part that has opened.
     *
     * @return array{total: array<string, mixed>|null, parts: list<array{part_id: int, balance: array<string, mixed>|null}>}
     */
    private function remaining(Request $request, Projection $projection, CarbonImmutable $today): array
    {
        $total = '0';
        $parts = [];

        foreach ($projection->balancesAtStartOf($today) as $partId => $balance) {
            $total = bcadd($total, (string) $balance->minor, 0);
            $parts[] = ['part_id' => $partId, 'balance' => $this->money($request, $balance)];
        }

        return ['total' => $this->money($request, Money::of((int) $total, $projection->currency)), 'parts' => $parts];
    }

    /**
     * An amount as the API shows it, or null.
     *
     * @return array<string, mixed>|null
     */
    private function money(Request $request, ?Money $money): ?array
    {
        return $money instanceof Money ? MoneyResource::make($money)->response($request)->getData(true)['data'] : null;
    }
}
