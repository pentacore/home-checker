<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\CostMonth;
use App\Costs\MonthKey;
use App\Costs\MonthLookup;
use App\Costs\StoredMonthView;
use App\Http\Controllers\Controller;
use App\Http\Resources\MonthResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The home page: the current month with its transfers, planned when it is not opened yet, and the month before it. It
 * only reads; every change on it is a call to the API from the browser. The props are the API's own resources.
 */
final class DashboardController extends Controller
{
    use ExplainsMonthProblems;

    #[TypefinderPage(
        component: 'Dashboard',
        props: [
            'month' => '?'.MonthResource::class,
            'previous' => '?'.MonthResource::class,
            'currentMonth' => 'string',
            'members' => 'list<array{id: int, name: string}>',
            'problem' => '?string',
        ],
    )]
    public function show(Request $request): Response
    {
        $household = $request->user()?->household;
        $current = CarbonImmutable::now()->startOfMonth();

        [$months, $problem] = $household === null
            ? [null, null]
            : $this->explained(function () use ($household, $current): array {
                $previous = MonthLookup::stored($household, $current->subMonth());

                return [
                    MonthResource::make(MonthLookup::view($household, $current))->withLines(),
                    $previous instanceof CostMonth ? MonthResource::make(StoredMonthView::of($previous)) : null,
                ];
            });

        return Inertia::render('Dashboard', [
            'month' => $months[0] ?? null,
            // The month before, only when it was opened: whether it is closed and its transfers received.
            'previous' => $months[1] ?? null,
            'currentMonth' => MonthKey::format($current),
            'members' => $this->membersOf($household),
            'problem' => $problem,
        ]);
    }
}
