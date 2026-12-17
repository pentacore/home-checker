<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonthLine;
use App\Costs\MonthKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListInvoiceImportsRequest;
use App\Http\Resources\InvoiceImportResource;
use App\Invoices\ImportQuery;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The invoice pages: the uploaded invoices, and one of them next to its PDF for a person to review. They only read;
 * every change on them (an upload, a confirmation, a discard) is a call to the API from the browser. The props are the
 * API's own resources, read through the same query the API uses.
 */
final class InvoiceImportController extends Controller
{
    use ValidatesPageQuery;

    /**
     * One page of the household's imports, newest first, as `GET /api/v1/invoice-imports` lists them: the `status` and
     * `cursor` are the API's own query, and a parameter that fails is dropped by a redirect to the page without it.
     * `bookings` names, for each confirmed import on the page, the month and the line its amount went to. `limits` are
     * what an upload may hold, which the browser checks before it sends (the API still has the last word).
     */
    #[TypefinderPage(
        component: 'invoices/Index',
        props: [
            'imports' => 'CursorPaginatedResourceCollection<'.InvoiceImportResource::class.'>',
            'filters' => 'array{status: ?string}',
            'bookings' => 'list<array{import_id: int, line_id: int, month: string}>',
            'limits' => 'array{maxFiles: int, maxFileKb: int}',
        ],
    )]
    public function index(Request $request): Response
    {
        $household = $request->user()->householdOrFail();
        $query = $this->validatedQuery($request, new ListInvoiceImportsRequest()->rules(), 'invoice-pages.index');
        $status = is_string($query['status'] ?? null) ? $query['status'] : null;

        $page = ImportQuery::page($household, $status === null ? null : InvoiceImportStatus::from($status));

        return Inertia::render('invoices/Index', [
            'imports' => InvoiceImportResource::collection($page)->response($request)->getData(true),
            'filters' => ['status' => $status],
            'bookings' => $this->bookings(array_values($page->items())),
            'limits' => [
                'maxFiles' => config()->integer('invoices.max_files'),
                'maxFileKb' => config()->integer('invoices.max_file_kb'),
            ],
        ]);
    }

    /**
     * One import with its review (while it waits for one), the groups and costs a person can put it on, and, once it
     * is confirmed, the month and line it went to. A foreign id is a 404, as in the API. `currentMonth` is the month the
     * household is in: an invoice for a later month cannot be confirmed yet.
     */
    #[TypefinderPage(
        component: 'invoices/Review',
        props: [
            'import' => InvoiceImportResource::class,
            'groups' => 'list<array{id: int, name: string}>',
            'items' => 'list<array{id: int, name: string, group: string}>',
            'currentMonth' => 'string',
            'booking' => '?array{import_id: int, line_id: int, month: string}',
        ],
    )]
    public function review(Request $request, InvoiceImport $import): Response
    {
        $household = $request->user()->householdOrFail();

        return Inertia::render('invoices/Review', [
            'import' => InvoiceImportResource::make($import)->withReview(),
            'groups' => $household->costGroups()->orderBy('name')->orderBy('id')->get()
                ->map(fn (CostGroup $group): array => ['id' => $group->id, 'name' => $group->name])
                ->values()
                ->all(),
            'items' => $household->costItems()->with('group')->orderBy('name')->orderBy('id')->get()
                ->map(fn (CostItem $item): array => ['id' => $item->id, 'name' => $item->name, 'group' => $item->group->name])
                ->values()
                ->all(),
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'booking' => $this->bookings([$import])[0] ?? null,
        ]);
    }

    /**
     * Where each confirmed import of the list put its amount: the line and the month it is in. An import whose line
     * has been deleted since has none. The lines are those the household's own imports name.
     *
     * @param  list<InvoiceImport>  $imports
     * @return list<array{import_id: int, line_id: int, month: string}>
     */
    private function bookings(array $imports): array
    {
        $lineIds = [];

        foreach ($imports as $import) {
            if ($import->status === InvoiceImportStatus::Confirmed && $import->cost_month_line_id !== null) {
                $lineIds[] = $import->cost_month_line_id;
            }
        }

        if ($lineIds === []) {
            return [];
        }

        $lines = CostMonthLine::query()->with('month')->whereIn('id', $lineIds)->get()->keyBy('id');
        $bookings = [];

        foreach ($imports as $import) {
            $line = $import->cost_month_line_id === null ? null : $lines->get($import->cost_month_line_id);

            if ($line instanceof CostMonthLine) {
                $bookings[] = ['import_id' => $import->id, 'line_id' => $line->id, 'month' => MonthKey::format($line->month->month)];
            }
        }

        return $bookings;
    }
}
