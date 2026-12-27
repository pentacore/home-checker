<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Personal;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Personal\ShowDebtHistoryRequest;
use App\Http\Requests\Api\Personal\ShowPersonalDebtRequest;
use App\Http\Requests\Api\Personal\ShowPersonalExpensesRequest;
use App\Http\Resources\PersonalDebtHistoryResource;
use App\Http\Resources\PersonalDebtResource;
use App\Http\Resources\PersonalDebtsHistoryResource;
use App\Http\Resources\PersonalDebtsResource;
use App\Http\Resources\PersonalExpensesResource;
use App\Http\Resources\PersonalMonthSummaryResource;
use App\Http\Resources\PersonalOverviewResource;
use App\Http\Resources\SharedMonthResource;
use App\Http\Resources\SharedPagePaymentResource;
use App\Http\Resources\SharedPageResource;
use App\Http\Resources\SharedPaymentsResource;
use App\Personal\Debts\DebtHistoryView;
use App\Personal\Debts\DebtOverview;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\HistoryOverview;
use App\Personal\PersonalAccess;
use App\Personal\PersonalMonths;
use App\Personal\PersonalPaymentView;
use App\Personal\PersonalShares;
use App\Personal\SharedExpenses;
use App\Personal\SharedPayments;
use App\Personal\ShareLevel;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Shared Personal Pages', 'What others in the household share with the caller of their own pages. It can be read and never changed.')]
final class SharedController extends Controller
{
    /**
     * List Shared Personal Pages
     *
     * Returns who shares something of their personal page with the caller, by id and name, with what can be asked for in `views`: `payments`, and `months` for the whole page: their months, those to come and their debts, and `expenses` when that includes what they spend and their overview. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return SharedPageResource::collection(PersonalShares::with($request->user()));
    }

    /**
     * List Shared Personal Payments
     *
     * Returns the payments someone shares with the caller, which may include that of a debt. With `payments` alone in `views` they are in `payments`, each with its amount, how often it is paid and the next and last payment, beside `sum`, what falls due this month, which is null when an exchange rate cannot be had. With `months` in `views` too they are listed as the owner's own, without `shared`, and the debts are listed by themselves. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    public function payments(Request $request, int $owner): AnonymousResourceCollection|SharedPaymentsResource
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::Picked);

        // Only the whole page gives the owner's own list. Anything less is `SharedPayments` and nothing else of them.
        return $share->level === ShareLevel::All
            ? SharedPagePaymentResource::collection(PersonalPaymentView::allFor($share))
            : SharedPaymentsResource::make(SharedPayments::of($share->owner));
    }

    /**
     * List Shared Personal Months
     *
     * Returns the months of someone who shares their whole page with the caller, the latest first, each with its `status`, as the owner's own list. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    public function months(Request $request, int $owner): AnonymousResourceCollection
    {
        return PersonalMonthSummaryResource::collection(PersonalMonths::listed(PersonalAccess::shared($request->user(), $owner, ShareLevel::All)));
    }

    /**
     * Show Shared Personal Month
     *
     * Returns one month of someone who shares their whole page with the caller, `month` being `YYYY-MM`, in full. When `left_before_expenses` is true the owner does not share what they spend, and `left` and `spread` are before it: say so with the figures. Otherwise the expenses are in them, and are there too. A null in `left`, `spread` or an amount means that it is not known, not that it is zero. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[PathParameter('month', 'The month as `YYYY-MM`.', example: '2026-12')]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller, or there is no such month.', type: 'array{message: string}')]
    public function month(Request $request, int $owner, CarbonImmutable $month): SharedMonthResource
    {
        return SharedMonthResource::make(SharedExpenses::month($request->user(), PersonalAccess::share($request->user(), $owner, ShareLevel::All), $month));
    }

    /**
     * List Shared Coming Personal Months
     *
     * Returns the 12 months after the current one of someone who shares their whole page with the caller, the nearest first, each in full. When `left_before_expenses` is true the owner does not share what they spend, and `left` and `spread` are before it: say so with the figures. Otherwise the expenses are in them, and are there too. A null in `left`, `spread` or an amount means that it is not known, not that it is zero. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    public function coming(Request $request, int $owner): AnonymousResourceCollection
    {
        return SharedMonthResource::collection(SharedExpenses::coming($request->user(), PersonalAccess::share($request->user(), $owner, ShareLevel::All)));
    }

    /**
     * List Shared Personal Debts
     *
     * Returns the debts of someone who shares their whole page with the caller, as the owner sees them, without `shared`, and without `category_id` when `views` lacks `expenses`: each with what is left, the next payment and a forecast, and what they come to. A total of null is not known, not zero. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    public function debts(Request $request, int $owner): PersonalDebtsResource
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::All);

        return PersonalDebtsResource::make(DebtOverview::of($share->owner, isOwn: false, tellsCategory: $share->includesExpenses()));
    }

    /**
     * Show Shared Personal Debt
     *
     * Returns one debt of someone who shares their whole page with the caller, in full and as the owner sees it, without `shared`, and without `category_id` when `views` lacks `expenses`: its balances, rates and plans, and the debt month by month. A balance is what is owed before that month's payment, as the lender shows it, without interest not yet paid; for a card it is the bill. A response lists at most 600 months: `from` (`YYYY-MM`) picks the first one, and `next_from` tells where the rest starts. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[PathParameter('sharedDebt', 'The id of one of their debts.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller, or the debt is not one of theirs.', type: 'array{message: string}')]
    public function debt(ShowPersonalDebtRequest $request, int $owner, string $sharedDebt): PersonalDebtResource
    {
        $share = PersonalAccess::share($request->user(), $owner, ShareLevel::All);

        return PersonalDebtResource::make(DebtView::find($share->owner, $sharedDebt, isOwn: false, from: $request->fromMonth(), tellsCategory: $share->includesExpenses()));
    }

    /**
     * Show Shared Personal Debts History
     *
     * Returns what all debts of someone who shares their whole page with the caller went through month by month, as the owner sees it: what was owed, borrowed, paid and cost, and the line of what they come to with a forecast for 12 months. A payment with `by_plan` is only what is planned, `started` is a debt that began to be followed and no new debt, and a null is not known, not zero: say so. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    public function debtsHistory(Request $request, int $owner): PersonalDebtsHistoryResource
    {
        return PersonalDebtsHistoryResource::make(HistoryOverview::of(PersonalAccess::share($request->user(), $owner, ShareLevel::All)->owner));
    }

    /**
     * Show Shared Personal Debt History
     *
     * Returns what one debt of someone who shares their whole page with the caller went through month by month, as the owner sees it, or with `loan` one loan of a collected debt: what was owed, borrowed, paid and cost, a line with a forecast for 12 months, and in `older` what was owed before it was followed. A payment with `by_plan` is only what is planned, `started` is no new debt, and a null is not known, not zero: say so. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[PathParameter('sharedDebt', 'The id of one of their debts.', type: 'string', format: 'uuid', example: '01942f1e-7c1b-7000-8000-000000000000')]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller, the debt is not one of theirs, or the loan not one of that debt.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The loan is not an id.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function debtHistory(ShowDebtHistoryRequest $request, int $owner, string $sharedDebt): PersonalDebtHistoryResource
    {
        return PersonalDebtHistoryResource::make(DebtHistoryView::find(PersonalAccess::share($request->user(), $owner, ShareLevel::All)->owner, $sharedDebt, $request->loanId()));
    }

    /**
     * List Shared Personal Expenses
     *
     * Returns what someone who shares their whole page and what they spend with the caller spent in a month, the present one unless `month` (`YYYY-MM`) says another: their own `expenses`, and apart from them the `shared` ones of the household's ledger. Amounts are integers in minor units (öre, cent). A manager gets every ledger entry the owner has a part in. A contributor gets those they have a part in themselves, and the owner's shares of the rest as one sum, `ledger`. There is nothing of the ledger in a month with `counts_ledger` false, which the owner opened before it counted. It is there when `views` has `expenses`. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The month is not a `YYYY-MM`, or more than 12 months ahead.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function expenses(ShowPersonalExpensesRequest $request, int $owner): PersonalExpensesResource
    {
        return PersonalExpensesResource::make(SharedExpenses::expenses($request->user(), PersonalAccess::share($request->user(), $owner, ShareLevel::All), $request->month()));
    }

    /**
     * Show Shared Personal Overview
     *
     * Returns where the money of someone who shares their whole page and what they spend with the caller went, by category, in the twelve months that end with `month` (`YYYY-MM`, the present one when left out). Amounts are integers in minor units (öre, cent). A month with `running` or `incomplete` on, or without a `total`, is not whole: say why beside it, from `missing` and `without_figure`, and never compare it with another month. The last month alone has the `entries` of each row. A manager sees it as the owner does. A contributor gets the ledger entries they have no part in as one row of the kind `ledger`, the household's costs as one row, and no `explanation`. It is there when `views` has `expenses`. It is private to the two of them, so do not pass it on. The token needs the `read` and `personal` abilities.
     */
    #[PathParameter('owner', 'The `owner_id` of someone who shares with the caller.', type: 'integer', example: 1)]
    #[ResponseDoc(403, 'The token does not have both the `read` and the `personal` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'Nobody with that id shares this with the caller.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The month is not a `YYYY-MM`, or more than 12 months ahead.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function overview(ShowPersonalExpensesRequest $request, int $owner): PersonalOverviewResource
    {
        return PersonalOverviewResource::make(SharedExpenses::overview($request->user(), PersonalAccess::share($request->user(), $owner, ShareLevel::All), $request->month()));
    }
}
