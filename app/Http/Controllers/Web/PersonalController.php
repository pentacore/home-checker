<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\CostsToCategorise;
use App\Costs\MonthKey;
use App\Costs\MonthStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\PartyResource;
use App\Http\Resources\PersonalDebtHistoryResource;
use App\Http\Resources\PersonalDebtResource;
use App\Http\Resources\PersonalDebtsHistoryResource;
use App\Http\Resources\PersonalDebtsResource;
use App\Http\Resources\PersonalExpensesResource;
use App\Http\Resources\PersonalMonthResource;
use App\Http\Resources\PersonalMonthSummaryResource;
use App\Http\Resources\PersonalOverviewResource;
use App\Http\Resources\PersonalPaymentResource;
use App\Http\Resources\PersonalPayResource;
use App\Http\Resources\PersonalShareResource;
use App\Http\Resources\SharedMonthResource;
use App\Http\Resources\SharedPagePaymentResource;
use App\Http\Resources\SharedPageResource;
use App\Http\Resources\SharedPaymentsResource;
use App\Models\User;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtHistoryView;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtMoves;
use App\Personal\Debts\DebtOverview;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\HistoryOverview;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\CategorySuggestions;
use App\Personal\Expenses\ExpenseList;
use App\Personal\Expenses\SamePurchases;
use App\Personal\Overview\PersonalOverview;
use App\Personal\PaymentDirection;
use App\Personal\PersonalAccess;
use App\Personal\PersonalCategory;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use App\Personal\PersonalPaymentView;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\SharedExpenses;
use App\Personal\SharedPayments;
use App\Personal\ShareLevel;
use App\Personal\ToCategorise;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The personal pages: the caller's own months, payments and debts, and what others share with them. They only read; every change on
 * them is a call to the API from the browser. The props are the API's own resources, and never a user.
 *
 * What is someone else's is looked up through `PersonalAccess` alone, on every request.
 */
final class PersonalController extends Controller
{
    /** What `expenseForm()` gives, for someone who may only look. */
    private const array NO_FORM = ['cards' => [], 'parties' => null, 'ledgerReaders' => [], 'uncountedMonths' => [], 'suggestions' => []];

    /**
     * A month of the caller's own, the current one when none is given. `month` is null until they have started, and then
     * nothing is stored by looking. `months` are those there is a page for, the latest first, and `coming` the 12 to come,
     * which go with the current month alone. `extraDebts` are the caller's own debts without a line in the month, while it is
     * open, for an extra payment. What the form for an expense needs is there for the owner alone (`expenseForm`).
     */
    #[TypefinderPage(
        component: 'personal/Month',
        props: [
            'month' => PersonalMonthResource::class.'|'.SharedMonthResource::class.'|null',
            'months' => 'list<'.PersonalMonthSummaryResource::class.'>',
            'coming' => 'list<'.PersonalMonthResource::class.'>|list<'.SharedMonthResource::class.'>',
            'extraDebts' => 'list<array{id: string, name: string, currency: string}>',
            'categories' => 'list<'.CategoryResource::class.'>',
            'cards' => 'list<array{id: string, name: string, from: string, until: string|null}>',
            'parties' => 'list<'.PartyResource::class.'>|null',
            'ledgerReaders' => 'list<int>',
            'uncountedMonths' => 'list<string>',
            'suggestions' => 'list<array{description: string, category_id: int}>',
            'today' => 'string',
            'currentMonth' => 'string',
            'baseCurrency' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string, expenses: bool}',
        ],
    )]
    public function month(Request $request, ?CarbonImmutable $month = null): Response
    {
        return $this->monthOf($request, $request->user(), $month);
    }

    /**
     * Where the caller's money went in a month, the present one when none is given: the twelve months of the overview, the month's
     * expenses, and with the present month what is entered for the days to come. There is a page for every month an expense can
     * be in, also before the caller has started; `canStart` says that they have not, and `closed` that the month takes no change.
     *
     * `samePurchases` are the ones they may have entered twice, and `unanswered` those they share the whole page with without
     * having said whether the expenses go with it. For someone else's page these, and all that is for the form, are empty.
     */
    #[TypefinderPage(
        component: 'personal/Expenses',
        props: [
            'month' => 'string',
            'overview' => PersonalOverviewResource::class,
            'expenses' => PersonalExpensesResource::class,
            'coming' => PersonalExpensesResource::class.'|null',
            'categories' => 'list<'.CategoryResource::class.'>',
            'cards' => 'list<array{id: string, name: string, from: string, until: string|null}>',
            'parties' => 'list<'.PartyResource::class.'>|null',
            'ledgerReaders' => 'list<int>',
            'uncountedMonths' => 'list<string>',
            'suggestions' => 'list<array{description: string, category_id: int}>',
            'samePurchases' => 'list<array{expense_id: string, entry_id: int}>',
            'unanswered' => 'list<array{member_id: int, name: string}>',
            'canStart' => 'bool',
            'closed' => 'bool',
            'today' => 'string',
            'currentMonth' => 'string',
            'baseCurrency' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string, expenses: bool}',
        ],
    )]
    public function expenses(Request $request, ?CarbonImmutable $month = null): Response
    {
        $owner = $request->user();
        $asked = $this->monthOfExpenses($month);

        return $this->expensesOf($request, $asked, PersonalOverview::of($owner, $asked), ExpenseList::in($owner, $asked, isOwn: true), [
            'coming' => $asked->isSameMonth(CarbonImmutable::now()) ? PersonalExpensesResource::make(ExpenseList::coming($owner)) : null,
            'categories' => $this->categories($request),
            ...$this->expenseForm($request),
            'samePurchases' => SamePurchases::for($owner, $asked),
            'unanswered' => $this->unanswered($owner),
            'canStart' => ! $owner->personalMonths()->exists(),
            'closed' => $owner->personalMonths()->where('month', $asked->toDateString())->where('status', MonthStatus::Closed)->exists(),
        ]);
    }

    /**
     * What can have a category, those without one first: the caller's own payments, debts and one-off lines of what goes out, and
     * for a manager the costs of the household and the lines made by hand in its months. `household` is null for a contributor.
     * They are names alone, without an amount. A payment or a debt that has ended is here too, as earlier months go by its
     * category, and so are the lines of closed months.
     */
    #[TypefinderPage(
        component: 'personal/Categorise',
        props: [
            'payments' => 'list<array{id: string, name: string, category_id: int|null}>',
            'debts' => 'list<array{id: string, name: string, category_id: int|null}>',
            'lines' => 'list<array{id: string, name: string, month: string, category_id: int|null}>',
            'household' => 'array{costs: list<array{id: int, name: string, group: string, category_id: int|null}>, lines: list<array{id: int, name: string, month: string, category_id: int|null}>}|null',
            'categories' => 'list<'.CategoryResource::class.'>',
        ],
    )]
    public function categorise(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('personal/Categorise', [
            'payments' => ToCategorise::payments($user),
            'debts' => ToCategorise::debts($user),
            'lines' => ToCategorise::lines($user),
            'household' => $user->isManager() ? CostsToCategorise::of($user->householdOrFail()) : null,
            'categories' => $this->categories($request),
        ]);
    }

    /**
     * The caller's own payments and pay, and how much each of the others may see.
     */
    #[TypefinderPage(
        component: 'personal/Payments',
        props: [
            'payments' => 'list<'.PersonalPaymentResource::class.'>|list<'.SharedPagePaymentResource::class.'>',
            'pays' => 'list<'.PersonalPayResource::class.'>',
            'shares' => 'list<'.PersonalShareResource::class.'>',
            'isPayer' => 'bool',
            'sharesDebt' => 'bool',
            'categories' => 'list<'.CategoryResource::class.'>',
            'currentMonth' => 'string',
            'baseCurrency' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string, expenses: bool}',
        ],
    )]
    public function payments(Request $request): Response
    {
        $owner = $request->user();
        $household = $owner->householdOrFail();

        return Inertia::render('personal/Payments', [
            'payments' => $this->data(PersonalPaymentResource::collection(PersonalPaymentView::all($owner)), $request),
            'pays' => $this->data(PersonalPayResource::collection($owner->personalPays()->orderByDesc('valid_from')->get()), $request),
            'shares' => $this->data(PersonalShareResource::collection(PersonalShares::levels($owner)), $request),
            'isPayer' => $household->payer_id === $owner->id,
            'sharesDebt' => $owner->personalDebts()->where('shared', true)->exists(),
            'categories' => $this->categories($request),
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'baseCurrency' => $household->base_currency,
            'readOnly' => false,
            'owner' => null,
        ]);
    }

    /**
     * The caller's own debts and what they come to. `replaceable` are the payments a new one can take the place of, and `seenBy`
     * the names of those who see the whole page, and so a new debt. `newDebtCategory` is the category a debt starts with, and
     * `movable` are the debts that can move into a new one that is made of loans, each from the month `from` (`YYYY-MM`) on.
     */
    #[TypefinderPage(
        component: 'personal/Debts',
        props: [
            'overview' => PersonalDebtsResource::class,
            'history' => PersonalDebtsHistoryResource::class,
            'replaceable' => 'list<array{id: string, name: string, currency: string}>',
            'seenBy' => 'list<string>',
            'categories' => 'list<'.CategoryResource::class.'>',
            'newDebtCategory' => 'int|null',
            'movable' => 'list<array{id: string, name: string, currency: string, from: string}>',
            'currentMonth' => 'string',
            'baseCurrency' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string, expenses: bool}',
        ],
        optional: ['history'],
    )]
    public function debts(Request $request): Response
    {
        $owner = $request->user();

        return $this->debtsOf($owner, forForm: [
            'replaceable' => $this->replaceable($owner),
            'seenBy' => array_values(array_map(
                fn (array $share): string => $share['member']->name,
                array_filter(PersonalShares::levels($owner), fn (array $share): bool => $share['level'] === ShareLevel::All),
            )),
            'categories' => $this->categories($request),
            'newDebtCategory' => PersonalCategory::ofDebts($owner),
        ]);
    }

    /**
     * One of the caller's own debts, month by month. `movable` is as for the list, and empty for a debt that is not made of loans.
     * `presentMonth` is whether the present month is open or closed: null when it is not opened, and for someone else's debt.
     */
    #[TypefinderPage(
        component: 'personal/Debt',
        props: [
            'debt' => PersonalDebtResource::class,
            'history' => PersonalDebtHistoryResource::class,
            'presentMonth' => MonthStatus::class.'|null',
            'movable' => 'list<array{id: string, name: string, currency: string, from: string}>',
            'categories' => 'list<'.CategoryResource::class.'>',
            'currentMonth' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string, expenses: bool}',
        ],
        optional: ['history'],
    )]
    public function debt(Request $request, PersonalDebt $debt): Response
    {
        return $this->debtOf($request->user(), $debt->id, $this->categories($request));
    }

    /**
     * Who shares with the caller, and what there is to see of each.
     */
    #[TypefinderPage(
        component: 'personal/Shared',
        props: ['people' => 'list<'.SharedPageResource::class.'>'],
    )]
    public function shared(Request $request): Response
    {
        return Inertia::render('personal/Shared', [
            'people' => $this->data(SharedPageResource::collection(PersonalShares::with($request->user())), $request),
        ]);
    }

    /**
     * The payments someone shares with the caller. Only the whole page gives the owner's own list, without the pay and what
     * they share with others; anything less is `SharedPayments` and nothing else of them.
     */
    #[TypefinderPage(
        component: 'personal/SharedPayments',
        props: [
            'owner' => 'array{id: int, name: string}',
            'shared' => SharedPaymentsResource::class,
            'currentMonth' => 'string',
        ],
    )]
    public function sharedPayments(Request $request, int $owner): Response
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::Picked);
        $currentMonth = MonthKey::format(CarbonImmutable::now());

        if ($share->level !== ShareLevel::All) {
            return Inertia::render('personal/SharedPayments', [
                'owner' => $this->nameOf($share->owner),
                'shared' => SharedPaymentsResource::make(SharedPayments::of($share->owner)),
                'currentMonth' => $currentMonth,
            ]);
        }

        return Inertia::render('personal/Payments', [
            'payments' => $this->data(SharedPagePaymentResource::collection(PersonalPaymentView::allFor($share)), $request),
            'pays' => [],
            'shares' => [],
            'isPayer' => false,
            'sharesDebt' => false,
            'categories' => [],
            'currentMonth' => $currentMonth,
            'baseCurrency' => $share->owner->householdOrFail()->base_currency,
            'readOnly' => true,
            'owner' => $this->ownerOf($share),
        ]);
    }

    /**
     * A month of someone who shares their whole page with the caller, as `SharedExpenses` lets them see it.
     */
    public function sharedMonth(Request $request, int $owner, ?CarbonImmutable $month = null): Response
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::All);

        return $this->monthOf($request, $share->owner, $month, $share);
    }

    /**
     * Where the money of someone went who shares it with the caller. All of it comes from `SharedExpenses`.
     */
    public function sharedExpenses(Request $request, int $owner, ?CarbonImmutable $month = null): Response
    {
        $caller = $request->user();
        $share = PersonalAccess::share($caller, $owner, ShareLevel::All);
        $asked = $this->monthOfExpenses($month);

        return $this->expensesOf($request, $asked, SharedExpenses::overview($caller, $share, $asked), SharedExpenses::expenses($caller, $share, $asked), [
            'coming' => null,
            'categories' => $this->categories($request),
            ...self::NO_FORM,
            'samePurchases' => [],
            'unanswered' => [],
            'canStart' => false,
            'closed' => false,
        ], $share);
    }

    /**
     * The debts of someone who shares their whole page with the caller.
     */
    public function sharedDebts(Request $request, int $owner): Response
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::All);

        return $this->debtsOf($share->owner, forForm: ['replaceable' => [], 'seenBy' => [], 'categories' => [], 'newDebtCategory' => null], share: $share);
    }

    /**
     * One debt of someone who shares their whole page with the caller.
     */
    public function sharedDebt(Request $request, int $owner, string $sharedDebt): Response
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::All);

        return $this->debtOf($share->owner, $sharedDebt, [], $share);
    }

    /**
     * @param  array{replaceable: list<array{id: string, name: string, currency: string}>, seenBy: list<string>, categories: array<mixed>, newDebtCategory: int|null}  $forForm
     * @param  PersonalShare|null  $share  what someone else reads it by; null for the owner, as below
     */
    private function debtsOf(User $owner, array $forForm, ?PersonalShare $share = null): Response
    {
        $overview = DebtOverview::of($owner, isOwn: ! $share instanceof PersonalShare, tellsCategory: $this->tellsCategory($share));

        return Inertia::render('personal/Debts', [
            'overview' => PersonalDebtsResource::make($overview),
            // Worked out from all months there are, so the page does not wait for it.
            'history' => Inertia::defer(fn (): PersonalDebtsHistoryResource => PersonalDebtsHistoryResource::make(HistoryOverview::of($owner)), rescue: true),
            ...$forForm,
            'movable' => $share instanceof PersonalShare ? [] : $this->movable($overview->debts),
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'baseCurrency' => $owner->householdOrFail()->base_currency,
            'readOnly' => $share instanceof PersonalShare,
            'owner' => $share instanceof PersonalShare ? $this->ownerOf($share) : null,
        ]);
    }

    /**
     * @param  array<mixed>  $categories
     */
    private function debtOf(User $owner, string $id, array $categories, ?PersonalShare $share = null): Response
    {
        // Someone outside a household has no such page.
        $owner->householdOrFail();

        $view = DebtView::find($owner, $id, isOwn: ! $share instanceof PersonalShare, tellsCategory: $this->tellsCategory($share));

        return Inertia::render('personal/Debt', [
            'debt' => PersonalDebtResource::make($view),
            'history' => Inertia::defer(fn (): PersonalDebtHistoryResource => PersonalDebtHistoryResource::make(DebtHistoryView::find($owner, $id)), rescue: true),
            'presentMonth' => $share instanceof PersonalShare ? null : $owner->personalMonths()->where('month', CarbonImmutable::now()->startOfMonth()->toDateString())->first()?->status,
            'movable' => $share instanceof PersonalShare || $view->debt->kind !== DebtKind::Collected ? [] : $this->movable($this->viewsOf($owner)),
            'categories' => $categories,
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'readOnly' => $share instanceof PersonalShare,
            'owner' => $share instanceof PersonalShare ? $this->ownerOf($share) : null,
        ]);
    }

    /**
     * The payments a new debt can take the place of: money out that is still to be paid. Whether it can is up to the months, and
     * `DebtEditor` answers for that.
     *
     * @return list<array{id: string, name: string, currency: string}>
     */
    private function replaceable(User $owner): array
    {
        return array_values(array_map(
            fn (PersonalPaymentView $view): array => ['id' => $view->payment->id, 'name' => $view->payment->name, 'currency' => $view->price->amount->currency],
            array_filter(
                PersonalPaymentView::all($owner),
                fn (PersonalPaymentView $view): bool => $view->payment->direction === PaymentDirection::Out && $view->nextMonth instanceof CarbonImmutable,
            ),
        ));
    }

    /**
     * @return list<DebtView>
     */
    private function viewsOf(User $owner): array
    {
        $forecasts = DebtForecasts::for($owner);

        return array_map(fn (PersonalDebt $debt): DebtView => DebtView::of($forecasts, $debt), $forecasts->debts());
    }

    /**
     * Those of the debts that can move into one that is made of loans, but for the ones that are paid off.
     *
     * @param  list<DebtView>  $views
     * @return list<array{id: string, name: string, currency: string, from: string}>
     */
    private function movable(array $views): array
    {
        $debts = array_map(fn (DebtView $view): PersonalDebt => $view->debt, array_filter($views, fn (DebtView $view): bool => ! $view->isOver()));

        return array_map(
            fn (array $one): array => ['id' => $one['debt']->id, 'name' => $one['debt']->name, 'currency' => $one['debt']->currency, 'from' => MonthKey::format($one['from'])],
            resolve(DebtMoves::class)->movable(array_values($debts)),
        );
    }

    /**
     * The debts something is owed on in an open month that has no line of them.
     *
     * @return list<array{id: string, name: string, currency: string}>
     */
    private function extraDebts(User $owner, PersonalMonthView $month): array
    {
        if ($month->status !== MonthStatus::Open) {
            return [];
        }

        $forecasts = DebtForecasts::for($owner);
        $there = array_map(fn (PersonalLineView $line): ?string => $line->debtId, $month->lines);
        $owed = fn (PersonalDebt $debt): bool => ($row = $forecasts->of($debt)->month($month->month)) instanceof DebtMonth && $row->owedMinor > 0;

        return array_values(array_map(
            fn (PersonalDebt $debt): array => ['id' => $debt->id, 'name' => $debt->name, 'currency' => $debt->currency],
            array_filter($forecasts->debts(), fn (PersonalDebt $debt): bool => ! in_array($debt->id, $there, true) && $owed($debt)),
        ));
    }

    private function monthOf(Request $request, User $owner, ?CarbonImmutable $month, ?PersonalShare $share = null): Response
    {
        // Someone outside a household has no such page.
        $owner->householdOrFail();

        $current = CarbonImmutable::now()->startOfMonth();
        $isCurrent = ! $month instanceof CarbonImmutable || $month->isSameMonth($current);
        $started = $owner->personalMonths()->exists();

        abort_if(! $started && ! $isCurrent, 404);

        [$shown, $coming] = match (true) {
            ! $started => [null, []],
            $share instanceof PersonalShare => [
                SharedMonthResource::make(SharedExpenses::month($request->user(), $share, $month ?? $current)),
                $isCurrent ? $this->data(SharedMonthResource::collection(SharedExpenses::coming($request->user(), $share)), $request) : [],
            ],
            default => [
                PersonalMonthResource::make(PersonalMonths::showOrFail($owner, $month ?? $current)),
                $isCurrent ? $this->data(PersonalMonthResource::collection(PersonalMonths::coming($owner)), $request) : [],
            ],
        };

        return Inertia::render('personal/Month', [
            'month' => $shown,
            'months' => $started ? $this->data(PersonalMonthSummaryResource::collection(PersonalMonths::listed($owner)), $request) : [],
            'coming' => $coming,
            'extraDebts' => $shown instanceof PersonalMonthResource ? $this->extraDebts($owner, $shown->resource) : [],
            ...($share instanceof PersonalShare ? ['categories' => [], ...self::NO_FORM] : ['categories' => $this->categories($request), ...$this->expenseForm($request)]),
            'today' => CarbonImmutable::today()->toDateString(),
            'currentMonth' => MonthKey::format($current),
            'baseCurrency' => $owner->householdOrFail()->base_currency,
            'readOnly' => $share instanceof PersonalShare,
            'owner' => $share instanceof PersonalShare ? $this->ownerOf($share) : null,
        ]);
    }

    /**
     * The first day of the month asked for, the present one when none is.
     *
     * @throws NotFoundHttpException for one there can be no expense in, by the limits of the API
     */
    private function monthOfExpenses(?CarbonImmutable $month): CarbonImmutable
    {
        $current = CarbonImmutable::now()->startOfMonth();
        abort_if($month instanceof CarbonImmutable && ($month->year < 1900 || $month > $current->addMonths(PersonalMonths::COMING)), 404);

        return $month ?? $current;
    }

    /**
     * @param  array<string, mixed>  $props  what differs between one's own page and someone else's
     */
    private function expensesOf(Request $request, CarbonImmutable $month, PersonalOverview $overview, ExpenseList $expenses, array $props, ?PersonalShare $share = null): Response
    {
        return Inertia::render('personal/Expenses', [
            'month' => MonthKey::format($month),
            'overview' => PersonalOverviewResource::make($overview),
            'expenses' => PersonalExpensesResource::make($expenses),
            ...$props,
            'today' => CarbonImmutable::today()->toDateString(),
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'baseCurrency' => $request->user()->householdOrFail()->base_currency,
            'readOnly' => $share instanceof PersonalShare,
            'owner' => $share instanceof PersonalShare ? $this->ownerOf($share) : null,
        ]);
    }

    /**
     * What the form for an expense needs besides the categories: the caller's cards with the months they are in use, up to the
     * one they are ended or moved, who can have a part in a shared one, which others read all of the ledger, the months opened
     * before the ledger counted (`YYYY-MM`), where a shared one counts for nothing, and the category that was last used for each
     * text. `parties` is null for whoever cannot write in the ledger.
     *
     * @return array{cards: list<array{id: string, name: string, from: string, until: string|null}>, parties: array<mixed>|null, ledgerReaders: list<int>, uncountedMonths: list<string>, suggestions: list<array{description: string, category_id: int}>}
     */
    private function expenseForm(Request $request): array
    {
        $user = $request->user();
        $household = $user->householdOrFail();
        $cards = $user->personalDebts()->where('kind', DebtKind::Card)->with('rates')->orderBy('name')->orderBy('id')->get();

        return [
            'cards' => array_values($cards->map(fn (PersonalDebt $card): array => [
                'id' => $card->id,
                'name' => $card->name,
                'from' => MonthKey::format($card->startsFrom()),
                'until' => $this->endOf($card),
            ])->all()),
            'parties' => $user->isManager() ? $this->data(PartyResource::collection(
                $household->members()->orderBy('name')->orderBy('id')->get()->concat($household->contacts()->orderBy('name')->orderBy('id')->get()),
            ), $request) : null,
            'ledgerReaders' => $user->isManager()
                ? array_values($household->members()->whereNull('deactivated_at')->whereKeyNot($user->id)->orderBy('id')->get()
                    ->filter(fn (User $member): bool => $member->isManager())->map(fn (User $member): int => $member->id)->all())
                : [],
            'uncountedMonths' => array_values($user->personalMonths()->where('counts_ledger', false)->orderBy('month')->get(['month'])
                ->map(fn (PersonalMonth $month): string => MonthKey::format($month->month))->all()),
            'suggestions' => CategorySuggestions::for($user),
        ];
    }

    /**
     * The first month a card is not in use any more as `YYYY-MM`, by the rule of `PersonalDebt::isCardInUseIn()`.
     */
    private function endOf(PersonalDebt $card): ?string
    {
        $ends = array_filter([$card->ended_from, $card->moved_from], fn (?CarbonImmutable $end): bool => $end instanceof CarbonImmutable);

        return $ends === [] ? null : MonthKey::format(min($ends));
    }

    /**
     * The household's categories in their order, those that can no longer be chosen last. What has one keeps it, so they have a name here.
     *
     * @return array<mixed>
     */
    private function categories(Request $request): array
    {
        return $this->data(CategoryResource::collection($request->user()->householdOrFail()->categories()->get()), $request);
    }

    /**
     * Those the whole page is shared with without the owner having said whether the expenses go with it, as when it was shared before there were any.
     *
     * @return list<array{member_id: int, name: string}>
     */
    private function unanswered(User $owner): array
    {
        return array_values(array_map(
            fn (array $share): array => ['member_id' => $share['member']->id, 'name' => $share['member']->name],
            array_filter(PersonalShares::levels($owner), fn (array $share): bool => $share['level'] === ShareLevel::All && $share['includesExpenses'] === null),
        ));
    }

    /**
     * Whether the one who looks may know of categories: the owner, and those who share what is spent.
     */
    private function tellsCategory(?PersonalShare $share): bool
    {
        return ! $share instanceof PersonalShare || $share->includesExpenses();
    }

    /**
     * All a page may know of someone who shares, besides what they share.
     *
     * @return array{id: int, name: string}
     */
    private function nameOf(User $owner): array
    {
        return ['id' => $owner->id, 'name' => $owner->name];
    }

    /**
     * The same on a whole page, with whether there is a page of their expenses to go to.
     *
     * @return array{id: int, name: string, expenses: bool}
     */
    private function ownerOf(PersonalShare $share): array
    {
        return [...$this->nameOf($share->owner), 'expenses' => $share->includesExpenses()];
    }

    /**
     * What the API answers with in `data`.
     *
     * @return array<mixed>
     */
    private function data(JsonResource $resource, Request $request): array
    {
        return $resource->response($request)->getData(true)['data'];
    }
}
