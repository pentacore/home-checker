<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\MonthKey;
use App\Costs\MonthStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\CostItemResource;
use App\Http\Resources\MoneyResource;
use App\Http\Resources\UtilityReadingResource;
use App\Money\Money;
use App\Utilities\UtilityEstimator;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The utilities page: one panel per utility cost with its readings by month. It only reads; every change on it is a
 * call to the API from the browser. The props are the API's own resources.
 */
final class UtilityController extends Controller
{
    /**
     * The utility items and, for each, its readings (the latest month first). `estimates` says what the next month
     * without a reading is planned at: the current month while it has no reading, else the month after it. `closedMonths`
     * are the months a reading can no longer be written for.
     */
    #[TypefinderPage(
        component: 'utilities/Index',
        props: [
            'items' => 'list<'.CostItemResource::class.'>',
            'readings' => 'list<array{item_id: int, readings: list<'.UtilityReadingResource::class.'>}>',
            'estimates' => 'list<array{item_id: int, month: string, amount: ?'.MoneyResource::class.'}>',
            'closedMonths' => 'list<string>',
            'currentMonth' => 'string',
        ],
    )]
    public function index(Request $request): Response
    {
        $household = $request->user()->householdOrFail();
        $current = CarbonImmutable::now()->startOfMonth();

        $items = $household->costItems()
            ->whereNotNull('utility_kind')
            ->with(['readings' => fn ($readings) => $readings->orderByDesc('month')])
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $readings = [];
        $estimates = [];

        foreach ($items as $item) {
            $readings[] = [
                'item_id' => $item->id,
                'readings' => UtilityReadingResource::collection($item->readings)->response($request)->getData(true)['data'],
            ];
            $estimates[] = $this->estimate($request, $item, $current);
        }

        return Inertia::render('utilities/Index', [
            'items' => CostItemResource::collection($items)->response($request)->getData(true)['data'],
            'readings' => $readings,
            'estimates' => $estimates,
            'closedMonths' => $household->costMonths()
                ->where('status', MonthStatus::Closed->value)
                ->orderByDesc('month')
                ->get()
                ->map(fn (CostMonth $month): string => MonthKey::format($month->month))
                ->values()
                ->all(),
            'currentMonth' => MonthKey::format($current),
        ]);
    }

    /**
     * What the first month from the current one on that has no reading is estimated at, from the item's loaded readings.
     *
     * @return array{item_id: int, month: string, amount: array<string, mixed>|null}
     */
    private function estimate(Request $request, CostItem $item, CarbonImmutable $current): array
    {
        $hasCurrent = $item->readings->contains(
            fn (UtilityReading $reading): bool => $reading->month->toDateString() === $current->toDateString(),
        );
        $month = $hasCurrent ? $current->addMonthNoOverflow() : $current;
        $amount = UtilityEstimator::estimateFrom($item->readings, $month);

        return [
            'item_id' => $item->id,
            'month' => MonthKey::format($month),
            'amount' => $amount instanceof Money
                ? MoneyResource::make($amount)->response($request)->getData(true)['data']
                : null,
        ];
    }
}
