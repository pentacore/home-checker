<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\Household;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CategoryStatisticsRequest;
use App\Http\Requests\Api\ChangesRequest;
use App\Http\Requests\Api\InterestStatisticsRequest;
use App\Http\Requests\Api\ItemsStatisticsRequest;
use App\Http\Requests\Api\StatisticsRangeRequest;
use App\Http\Requests\Api\YearOverYearRequest;
use App\Http\Resources\Statistics\CategoriesResource;
use App\Http\Resources\Statistics\ChangesResource;
use App\Http\Resources\Statistics\InterestResource;
use App\Http\Resources\Statistics\ItemsResource;
use App\Http\Resources\Statistics\OverviewResource;
use App\Http\Resources\Statistics\UtilitiesResource;
use App\Http\Resources\Statistics\YearOverYearResource;
use App\Statistics\CategorySeries;
use App\Statistics\ChangesSince;
use App\Statistics\ClosedMonths;
use App\Statistics\HouseholdParties;
use App\Statistics\InterestSeries;
use App\Statistics\ItemSeries;
use App\Statistics\MonthSeries;
use App\Statistics\UtilityTrends;
use App\Statistics\YearOverYear;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;

#[Group('Statistics', 'What the household spent, read from its closed months: totals, groups, items, changes, years against years, utilities and the mortgage interest, and by category from its open months too. Every other figure is the frozen base-currency amount of a closed month and can be explained by its lines; nothing is stored or changed.')]
final class StatisticsController extends Controller
{
    /**
     * Get Statistics Overview
     *
     * Returns the household's closed months, the earliest first, from `from` to `to` (`YYYY-MM`; the latest 12 closed months when both are left out; at most 240 months); the token needs the `read` ability. Each month has its `total` (the sum of its lines), `from_savings` (the part paid from savings), `shared` (what was split), its `groups` (the totals per cost group name as the lines froze it), its `payer_id` and `members`, one entry per person of that month with their `role` (`payer`, `share` or `fixed`) and their `amount`, as the month page shows it: a person's `amount` is what they transferred, the transfer set by hand when `overridden` is true (with `override_reason`) and else the `calculated` one, and the payer's `amount` is `shared` less all transfers, so the amounts always add up to `shared`; `parts_unrounded` is the sum of the person's frozen line parts before the transfer was rounded up, and `calculated` and `parts_unrounded` are null for the payer. `people` names everyone who took part in a month of the range, deactivated members included, the household's current payer first and then by id. Only closed months count, and only months that were closed appear: a month without a closed month is not made up. `totals` adds the range up, per person in `members` too, and lists the month keys it was built from; the household's `payer_id` is given as well. A household without closed months gets empty lists.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A month is not `YYYY-MM`, the range runs backwards or holds more than 240 months.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function overview(StatisticsRangeRequest $request): OverviewResource
    {
        $household = $this->household($request);
        $closed = new ClosedMonths($household);
        $range = $closed->resolve($request->fromMonth(), $request->toMonth());
        $parties = HouseholdParties::of($household);

        return OverviewResource::make([
            'currency' => $household->base_currency,
            'range' => $range,
            'payer_id' => $parties->payerId,
            'overview' => MonthSeries::load($closed, $range, $parties),
        ]);
    }

    /**
     * Get Item Statistics
     *
     * Returns each cost item's base amount month by month over the closed months from `from` to `to` (`YYYY-MM`; the latest 12 closed months when both are left out; at most 240 months), the largest total first; the token needs the `read` ability. Items are told apart by the item name and group name each line froze when its month closed, so an item that was renamed or moved is one series under its old names and another under its new ones, a one-off line is an item under its own name, and names are matched exactly (a different case or spacing is another item). A series is sparse: only months with a line are in it. Each item has its first and last month and amount, the `change` between them, `change_percent` (a string, null when the first amount is 0) and the `months` it was built from. `group` keeps one cost group only. At most 500 items are listed; `truncated` says when the smallest were left out. Only closed months count.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A month is not `YYYY-MM`, the range runs backwards or holds more than 240 months, or the group is not a text.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function items(ItemsStatisticsRequest $request): ItemsResource
    {
        $household = $this->household($request);
        $closed = new ClosedMonths($household);
        $range = $closed->resolve($request->fromMonth(), $request->toMonth());

        return ItemsResource::make([
            'currency' => $household->base_currency,
            'range' => $range,
            'items' => ItemSeries::load($closed, $range, $request->group()),
        ]);
    }

    /**
     * Get Changes Since a Month
     *
     * Compares each item's base amount in the closed month `since` (`YYYY-MM`, required) with the latest closed month, the months in between ignored; the token needs the `read` ability. Items are told apart by the item and group names the lines froze. A row has `before`, `after`, `change`, `change_percent` (a string, null when `before` is 0) and a `status`: `increased`, `decreased` or `unchanged` for an item in both months, `new` for one only in the latest month, `ended` for one only in `since`. An item in both months whose amount in its own currency is the same but whose base amount moved because of the exchange rate is `increased` or `decreased` with `rate_only` true. Rows are sorted by the size of the change, the largest first, and the total change is what the rows add up to. A `since` that is not a month the household closed is refused.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, '`since` is missing, is not `YYYY-MM`, or is not a month the household closed.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function changes(ChangesRequest $request): ChangesResource
    {
        $household = $this->household($request);

        return ChangesResource::make([
            'currency' => $household->base_currency,
            'changes' => ChangesSince::between(new ClosedMonths($household), $request->sinceMonth()),
        ]);
    }

    /**
     * Get Year over Year
     *
     * Compares the calendar year `year` (1900 to 2100; the year of the latest closed month when left out) with the year before it, month by month, over the months closed in both years; the token needs the `read` ability. A month closed in only one of the years is left out of every figure and `months_compared` says how many months were compared. Each compared month has both years' totals, the difference and `change_percent` (a string, null when the earlier total is 0); `groups` has the same per cost group name as the lines froze it, summed over the compared months, so the group differences add up to the difference of the totals. Only closed months count. A household with no closed month gets a null `year`.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, '`year` is not a whole year from 1900 to 2100.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function yearOverYear(YearOverYearRequest $request): YearOverYearResource
    {
        $household = $this->household($request);

        return YearOverYearResource::make([
            'currency' => $household->base_currency,
            'comparison' => YearOverYear::compare(new ClosedMonths($household), $request->year()),
        ]);
    }

    /**
     * Get Utility Statistics
     *
     * Returns, for each utility item (electricity, water and the like), its readings and the amounts its closed months' lines counted, month by month over the closed months from `from` to `to` (`YYYY-MM`; the latest 12 closed months when both are left out; at most 240 months); the token needs the `read` ability. A reading has the month's `inputs` (for electricity the prices, `kwh` and the grid fee; for a metered utility the unit price and `quantity`) and the `total` computed when it was saved; the readings of months that are not closed do not count. Each item also has the average of its closed amounts and of its readings' totals over the range, rounded half up to a whole minor unit. A series is sparse: only months with a reading or a line are in it. An item counts as a utility by what it is now, so one that stopped being a utility is not listed with its past months.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A month is not `YYYY-MM`, the range runs backwards or holds more than 240 months.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function utilities(StatisticsRangeRequest $request): UtilitiesResource
    {
        $household = $this->household($request);
        $closed = new ClosedMonths($household);
        $range = $closed->resolve($request->fromMonth(), $request->toMonth());

        return UtilitiesResource::make([
            'currency' => $household->base_currency,
            'range' => $range,
            'utilities' => UtilityTrends::load($closed, $range),
        ]);
    }

    /**
     * Get Interest Statistics
     *
     * Returns the mortgage's interest and amortisation month by month from `from` to `to` (`YYYY-MM`; 12 months before to 12 months after the current month when both are left out; at most 240 months), in total and per loan part; the token needs the `read` ability. A month and part the bank reported figures for uses them and is flagged `actual`; any other month is the baseline projection's. Unlike the other statistics it reaches into the future. A month in which every part is paid off or not yet open is not listed, and a household without a mortgage gets empty lists. Nothing is stored: the baseline is read, never made.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A month is not `YYYY-MM`, the range runs backwards or holds more than 240 months.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function interest(InterestStatisticsRequest $request): InterestResource
    {
        $household = $this->household($request);
        $range = InterestSeries::range($request->fromMonth(), $request->toMonth(), now()->toImmutable());

        return InterestResource::make([
            'range' => $range,
            'interest' => InterestSeries::load($household, $range),
        ]);
    }

    /**
     * Get Category Statistics
     *
     * Returns where the household's money went, by category, in each month it has opened from `from` to `to` (`YYYY-MM`; the latest 12 months to the present one when both are left out; at most 240 months), the earliest first; the token needs the `read` ability. It counts the household's costs in full, and the members' shares of the ledger expenses that at least two members have a share in. `from_savings` is the part of the costs paid from savings, which the total has too. Amounts are integers in minor units (öre, cent). A category is that of the cost today, also for a closed month. Unlike the other statistics it has open months, with `closed` false, which can still change. A month with `incomplete` on has a cost without a figure that counts as zero: say so, and never compare it with another month. It does not tell what anyone bought for themselves, nor who paid.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'A month is not `YYYY-MM`, the range runs backwards or holds more than 240 months.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function categories(CategoryStatisticsRequest $request): CategoriesResource
    {
        $household = $this->household($request);
        $range = CategorySeries::range($request->fromMonth(), $request->toMonth(), now()->toImmutable());

        return CategoriesResource::make([
            'currency' => $household->base_currency,
            'range' => $range,
            'series' => CategorySeries::for($household, $range),
        ]);
    }

    /**
     * The caller's household, or a 404 when the person belongs to none.
     */
    private function household(StatisticsRangeRequest|ItemsStatisticsRequest|ChangesRequest|YearOverYearRequest|InterestStatisticsRequest|CategoryStatisticsRequest $request): Household
    {
        return $request->user()->householdOrFail();
    }
}
