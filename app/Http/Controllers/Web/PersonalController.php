<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Costs\MonthKey;
use App\Costs\MonthStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PersonalDebtResource;
use App\Http\Resources\PersonalDebtsResource;
use App\Http\Resources\PersonalMonthResource;
use App\Http\Resources\PersonalMonthSummaryResource;
use App\Http\Resources\PersonalPaymentResource;
use App\Http\Resources\PersonalPayResource;
use App\Http\Resources\PersonalShareResource;
use App\Http\Resources\SharedMonthResource;
use App\Http\Resources\SharedPagePaymentResource;
use App\Http\Resources\SharedPageResource;
use App\Http\Resources\SharedPaymentsResource;
use App\Models\User;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtOverview;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentDirection;
use App\Personal\PersonalAccess;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonths;
use App\Personal\PersonalMonthView;
use App\Personal\PersonalPaymentView;
use App\Personal\PersonalShare;
use App\Personal\PersonalShares;
use App\Personal\SharedExpenses;
use App\Personal\SharedPayments;
use App\Personal\ShareLevel;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Inertia\Inertia;
use Inertia\Response;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The personal pages: the caller's own months, payments and debts, and what others share with them. They only read; every change on
 * them is a call to the API from the browser. The props are the API's own resources, and never a user.
 *
 * What is someone else's is looked up through `PersonalAccess` alone, on every request.
 */
final class PersonalController extends Controller
{
    /**
     * A month of the caller's own, the current one when none is given. `month` is null until they have started, and then
     * nothing is stored by looking. `months` are those there is a page for, the latest first, and `coming` the 12 to come,
     * which go with the current month alone. `extraDebts` are the caller's own debts without a line in the month, while it is
     * open, for an extra payment.
     */
    #[TypefinderPage(
        component: 'personal/Month',
        props: [
            'month' => PersonalMonthResource::class.'|'.SharedMonthResource::class.'|null',
            'months' => 'list<'.PersonalMonthSummaryResource::class.'>',
            'coming' => 'list<'.PersonalMonthResource::class.'>|list<'.SharedMonthResource::class.'>',
            'extraDebts' => 'list<array{id: string, name: string, currency: string}>',
            'currentMonth' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string}',
        ],
    )]
    public function month(Request $request, ?CarbonImmutable $month = null): Response
    {
        return $this->monthOf($request, $request->user(), $month);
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
            'currentMonth' => 'string',
            'baseCurrency' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string}',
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
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'baseCurrency' => $household->base_currency,
            'readOnly' => false,
            'owner' => null,
        ]);
    }

    /**
     * The caller's own debts and what they come to. `replaceable` are the payments a new one can take the place of, and `seenBy`
     * the names of those who see the whole page, and so a new debt.
     */
    #[TypefinderPage(
        component: 'personal/Debts',
        props: [
            'overview' => PersonalDebtsResource::class,
            'replaceable' => 'list<array{id: string, name: string, currency: string}>',
            'seenBy' => 'list<string>',
            'currentMonth' => 'string',
            'baseCurrency' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string}',
        ],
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
        ]);
    }

    /**
     * One of the caller's own debts, month by month.
     */
    #[TypefinderPage(
        component: 'personal/Debt',
        props: [
            'debt' => PersonalDebtResource::class,
            'currentMonth' => 'string',
            'readOnly' => 'bool',
            'owner' => '?array{id: int, name: string}',
        ],
    )]
    public function debt(Request $request, PersonalDebt $debt): Response
    {
        return $this->debtOf($request->user(), $debt->id);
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
            'currentMonth' => $currentMonth,
            'baseCurrency' => $share->owner->householdOrFail()->base_currency,
            'readOnly' => true,
            'owner' => $this->nameOf($share->owner),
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
     * The debts of someone who shares their whole page with the caller.
     */
    public function sharedDebts(Request $request, int $owner): Response
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::All);

        return $this->debtsOf($share->owner, forForm: ['replaceable' => [], 'seenBy' => []], share: $share);
    }

    /**
     * One debt of someone who shares their whole page with the caller.
     */
    public function sharedDebt(Request $request, int $owner, string $sharedDebt): Response
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::All);

        return $this->debtOf($share->owner, $sharedDebt, $share);
    }

    /**
     * @param  array{replaceable: list<array{id: string, name: string, currency: string}>, seenBy: list<string>}  $forForm
     * @param  PersonalShare|null  $share  what someone else reads it by; null for the owner, as below
     */
    private function debtsOf(User $owner, array $forForm, ?PersonalShare $share = null): Response
    {
        return Inertia::render('personal/Debts', [
            'overview' => PersonalDebtsResource::make(DebtOverview::of($owner, isOwn: ! $share instanceof PersonalShare, tellsCategory: $this->tellsCategory($share))),
            ...$forForm,
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'baseCurrency' => $owner->householdOrFail()->base_currency,
            'readOnly' => $share instanceof PersonalShare,
            'owner' => $share instanceof PersonalShare ? $this->nameOf($owner) : null,
        ]);
    }

    private function debtOf(User $owner, string $id, ?PersonalShare $share = null): Response
    {
        // Someone outside a household has no such page.
        $owner->householdOrFail();

        return Inertia::render('personal/Debt', [
            'debt' => PersonalDebtResource::make(DebtView::find($owner, $id, isOwn: ! $share instanceof PersonalShare, tellsCategory: $this->tellsCategory($share))),
            'currentMonth' => MonthKey::format(CarbonImmutable::now()),
            'readOnly' => $share instanceof PersonalShare,
            'owner' => $share instanceof PersonalShare ? $this->nameOf($owner) : null,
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
            'currentMonth' => MonthKey::format($current),
            'readOnly' => $share instanceof PersonalShare,
            'owner' => $share instanceof PersonalShare ? $this->nameOf($owner) : null,
        ]);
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
     * What the API answers with in `data`.
     *
     * @return array<mixed>
     */
    private function data(JsonResource $resource, Request $request): array
    {
        return $resource->response($request)->getData(true)['data'];
    }
}
