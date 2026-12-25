<?php

declare(strict_types=1);

namespace App\Costs;

use App\Households\MemberIncome;
use App\Money\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * Works out how a stored month shows: every line's split, and what the month adds up to.
 *
 * An open month is calculated from its lines, the incomes in force and the household's rounding step as they are now,
 * with a line still waiting for its conversion counting zero (and flagged in `pendingConversions` of the split). A line
 * and a month that closed with frozen figures show those, whatever the incomes and the rounding are now. The people are
 * always the ones the month is stored with.
 */
final class StoredMonthView
{
    /** What showing a stored month reads, to load with it. */
    public const array RELATIONS = ['payer', 'participants.user', 'lines.item', 'lines.shares'];

    /** The same for many months at once, so that none of them asks for the invoices of its own lines. */
    public const array LIST_RELATIONS = [...self::RELATIONS, 'lines.invoiceImport:id,original_name'];

    /**
     * Every income version of whoever is in the months, also someone who has left the household since: read once, to
     * give to `of()` for each of them.
     *
     * @param  Collection<array-key, CostMonth>  $months  With `participants` loaded.
     * @return Collection<int, MemberIncome>
     */
    public static function incomesFor(Collection $months): Collection
    {
        $people = $months->flatMap(fn (CostMonth $month): array => [$month->payer_id, ...$month->participants->pluck('user_id')->all()])->unique();

        return MemberIncome::query()->whereIn('user_id', $people)->get();
    }

    /**
     * @param  Collection<int, MemberIncome>|null  $incomes  Every income version of the month's sharers, when the caller has them already; asked for when an open month needs them.
     *
     * @throws Exceptions\MonthCannotBePlanned when an open month splits by income and one of several sharers has no income in force then
     */
    public static function of(CostMonth $month, ?Collection $incomes = null): MonthView
    {
        $baseCurrency = $month->household->base_currency;
        $parties = MonthParties::ofMonth($month);
        $incomeShares = null;
        $ratios = function (SplitRule $rule) use (&$incomeShares, &$incomes, $parties, $month): array {
            if ($rule === SplitRule::IncomeShare) {
                $incomeShares ??= $parties->incomeShares($incomes ??= $parties->incomes(), $month->month);
            }

            return $parties->ratios($rule, $incomeShares ?? []);
        };

        // One query for the invoices of every line, however many lines there are.
        $month->lines->loadMissing('invoiceImport:id,original_name');

        $views = [];
        $shares = [];
        $total = Money::zero($baseCurrency);
        $fromSavings = Money::zero($baseCurrency);
        $pending = 0;

        foreach ($month->lines as $line) {
            // Until it is converted a line has no amount in the base currency, so it counts nothing and shares nothing.
            $base = $line->base_minor === null ? null : Money::of($line->base_minor, $baseCurrency);
            // A line never counts more from savings than it costs, even if its cost fell after the savings were set.
            $savings = $base instanceof Money ? Money::of(min($line->from_savings_minor, $base->minor), $baseCurrency) : Money::zero($baseCurrency);
            $counted = $base ?? Money::zero($baseCurrency);

            $share = self::frozenSplit($line, $counted, $savings, $parties) ?? MonthSplitter::line($counted, $savings, $ratios($line->split_rule));

            $views[] = self::lineView($month, $line, $base, $savings, $share);
            $shares[] = $share;
            $total = $total->plus($counted);
            $fromSavings = $fromSavings->plus($savings);
            $pending += $base instanceof Money ? 0 : 1;
        }

        $split = MonthSplitter::month(
            $shares,
            $total,
            $fromSavings,
            Money::of($month->household->transfer_rounding_minor, $baseCurrency),
            $parties->participants,
        );

        return new MonthView(
            $month->month,
            $month->status,
            $month->payer_id,
            $split->asStored($pending, self::frozenShared($month, $parties)),
            $views,
        );
    }

    /**
     * One stored line of a month as it is shown.
     *
     * @throws Exceptions\MonthCannotBePlanned when the line splits by income and a member has no income in force then
     */
    public static function lineOf(CostMonth $month, CostMonthLine $line): MonthLineView
    {
        foreach (self::of($month)->lines as $view) {
            if ($view->id === $line->id) {
                return $view;
            }
        }

        throw new ModelNotFoundException;
    }

    /**
     * The line as it was split when its month closed; null when a sharer's part is not frozen, so it has to be calculated.
     */
    private static function frozenSplit(CostMonthLine $line, Money $base, Money $savings, MonthParties $parties): ?LineSplit
    {
        $frozen = $line->shares->keyBy('user_id');
        $shared = $base->minus($savings);
        $payerPart = $shared;
        $parts = [];
        $ratios = [];

        foreach ($parties->participants as $participant) {
            if ($participant->kind !== ContributionKind::Share) {
                continue;
            }

            $share = $frozen->get($participant->userId);

            if (! $share instanceof CostMonthLineShare) {
                return null;
            }

            $parts[$participant->userId] = Money::of($share->part_minor, $base->currency);
            $ratios[$participant->userId] = $share->ratio;
            $payerPart = $payerPart->minus($parts[$participant->userId]);
        }

        return new LineSplit($shared, $parts, $ratios, $payerPart);
    }

    /**
     * The shared total a closed month froze; null while the month, or the transfer of anyone in it, is not frozen.
     */
    private static function frozenShared(CostMonth $month, MonthParties $parties): ?Money
    {
        foreach ($parties->participants as $participant) {
            if (! $participant->frozen instanceof Money) {
                return null;
            }
        }

        return $month->shared_total_minor === null ? null : Money::of($month->shared_total_minor, $month->household->base_currency);
    }

    private static function lineView(CostMonth $month, CostMonthLine $line, ?Money $base, Money $savings, LineSplit $share): MonthLineView
    {
        return new MonthLineView(
            id: $line->id,
            itemId: $line->cost_item_id,
            name: $line->item_name,
            group: $line->group_name,
            source: $line->source,
            splitRule: $line->split_rule,
            planned: Money::of($line->planned_minor, $line->currency),
            actual: $line->actual_minor === null ? null : Money::of($line->actual_minor, $line->currency),
            original: $line->effective(),
            base: $base,
            rate: $line->rate,
            rateDate: $line->rate_date,
            rateOverridden: $line->rate_overridden,
            occurredOn: $line->occurred_on,
            fromSavings: $savings,
            note: $line->note,
            share: $share,
            basis: self::basis($line),
            payerId: $month->payer_id,
            invoiceId: $line->invoice_import_id,
            invoiceName: $line->invoiceImport?->original_name,
            actualFromMortgage: $line->actual_from_mortgage,
            usedMonth: $line->item?->usedMonth($month->month),
            categoryId: $line->item instanceof CostItem ? $line->item->category_id : $line->category_id,
        );
    }

    /**
     * Where the amount comes from. A line that was paid goes by its rule; a line still at the amount the mortgage's baseline
     * projection had for the month is `mortgage` (the line remembers it, so a month that closed on it, or an item that was
     * unlinked since, still says so); any other line that is not a utility goes by its rule; a utility line still at its planned
     * amount is an estimate, or nothing at all when that amount is zero.
     *
     * @return 'rule'|'estimate'|'no_data'|'mortgage'
     */
    private static function basis(CostMonthLine $line): string
    {
        if ($line->actual_minor !== null) {
            return 'rule';
        }

        if ($line->planned_from_mortgage) {
            return 'mortgage';
        }

        if ($line->item?->utility_kind === null) {
            return 'rule';
        }

        return $line->planned_minor === 0 ? 'no_data' : 'estimate';
    }
}
