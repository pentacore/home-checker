<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListLedgerEntriesRequest;
use App\Http\Requests\Api\ListMyLedgerEntriesRequest;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\LedgerBalanceResource;
use App\Http\Resources\LedgerEntryResource;
use App\Http\Resources\OwnBalanceResource;
use App\Http\Resources\OwnLedgerEntryResource;
use App\Http\Resources\PartyResource;
use App\Ledger\Balance;
use App\Ledger\BalanceCalculator;
use App\Ledger\BalanceView;
use App\Ledger\EntryQuery;
use App\Ledger\LedgerEntry;
use App\Ledger\OwnLedger;
use App\Ledger\PartyNames;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The ledger page: who owes whom, and the entries behind it. It only reads; every change on it is a call to the API
 * from the browser. The props are the API's own resources, read through the same lookups the API uses.
 *
 * Anyone but a manager gets a page of their own instead, with the entries and balances they are part of.
 */
final class LedgerController extends Controller
{
    use ValidatesPageQuery;

    /**
     * The household's balances and one page of its entries, as `GET /api/v1/ledger/balances` and
     * `GET /api/v1/ledger/entries` return them. The filters are the API's own query, validated by its rules: a
     * parameter that fails is dropped by a redirect to the page without it. `filters` echoes the ones in force;
     * with both `party` and `with` the entries carry a `pair_effect`. `parties` are the members and contacts an entry
     * can name, `categories` what an expense can be for; `today` is the day the household is on, which a new entry starts from.
     */
    #[TypefinderPage(
        component: 'ledger/Index',
        props: [
            'balances' => 'list<'.LedgerBalanceResource::class.'>',
            'entries' => 'CursorPaginatedResourceCollection<'.LedgerEntryResource::class.'>',
            'parties' => 'list<'.PartyResource::class.'>',
            'filters' => 'array{kind: ?string, party: ?string, with: ?string, from: ?string, to: ?string}',
            'categories' => 'list<'.CategoryResource::class.'>',
            'baseCurrency' => 'string',
            'today' => 'string',
        ],
    )]
    #[TypefinderPage(
        component: 'own/Ledger',
        props: [
            'balances' => 'list<'.OwnBalanceResource::class.'>',
            'entries' => 'CursorPaginatedResourceCollection<'.OwnLedgerEntryResource::class.'>',
        ],
    )]
    public function index(Request $request): Response
    {
        $user = $request->user();

        // Before anything of the household is read.
        if (! $user->isManager()) {
            return $this->own($request, $user);
        }

        $household = $user->householdOrFail();
        $query = $this->validatedQuery($request, $this->queryRules($request), 'ledger-pages.index');

        $page = EntryQuery::page($household, ListLedgerEntriesRequest::filtersOf($query));
        $names = PartyNames::for($household);

        $entries = LedgerEntryResource::collection(
            $page->entries->through(fn (LedgerEntry $entry): LedgerEntryResource => new LedgerEntryResource($entry, $page->names, $page->pairEffect($entry))),
        );
        $balances = LedgerBalanceResource::collection(
            array_map(fn (Balance $balance): BalanceView => new BalanceView($balance, $names), BalanceCalculator::for($household)->pairs()),
        );

        return Inertia::render('ledger/Index', [
            'balances' => $balances->response($request)->getData(true)['data'],
            'entries' => $entries->response($request)->getData(true),
            'parties' => PartyResource::collection(
                $household->members()->orderBy('name')->orderBy('id')->get()
                    ->concat($household->contacts()->orderBy('name')->orderBy('id')->get()),
            )->response($request)->getData(true)['data'],
            'filters' => [
                'kind' => is_string($query['kind'] ?? null) ? $query['kind'] : null,
                'party' => is_string($query['party'] ?? null) ? $query['party'] : null,
                'with' => is_string($query['with'] ?? null) ? $query['with'] : null,
                'from' => is_string($query['from'] ?? null) ? $query['from'] : null,
                'to' => is_string($query['to'] ?? null) ? $query['to'] : null,
            ],
            'categories' => CategoryResource::collection($household->categories()->get())->response($request)->getData(true)['data'],
            'baseCurrency' => $household->base_currency,
            'today' => CarbonImmutable::now()->toDateString(),
        ]);
    }

    /**
     * What `GET /api/v1/me/ledger/balances` and `GET /api/v1/me/ledger/entries` return. There are no filters: only the
     * `cursor` of the query is read.
     */
    private function own(Request $request, User $user): Response
    {
        $this->validatedQuery($request, new ListMyLedgerEntriesRequest()->rules(), 'ledger-pages.index');

        $ledger = OwnLedger::of($user);
        $entries = OwnLedgerEntryResource::pageOf($ledger);

        return Inertia::render('own/Ledger', [
            'balances' => OwnBalanceResource::collection($ledger->balances())->response($request)->getData(true)['data'],
            'entries' => $entries->response($request)->getData(true),
        ]);
    }

    /**
     * The API's rules for the entries, with one more for the page: a `with` without a `party` is refused here too, so
     * the redirect drops both (the API alone would only name the missing `party`, and the redirect would keep `with`
     * and land on the same refusal again).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    private function queryRules(Request $request): array
    {
        $rules = new ListLedgerEntriesRequest()->rules();
        $rules['with'] = [
            ...(array) $rules['with'],
            function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                if (! $request->query->has('party')) {
                    $fail('A party is needed with `with`.');
                }
            },
        ];

        return $rules;
    }
}
