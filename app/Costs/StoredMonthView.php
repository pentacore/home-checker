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
 * with a line still waiting for its conversion counting zero (and flagged in `pendingConversions` of the totals). A line and a month that closed with frozen figures show
 * those, whatever the incomes and the rounding are now.
 */
final class StoredMonthView
{
    /**
     * @param  Collection<int, MemberIncome>|null  $incomes  Every income version of the month's two members, when the caller has them already; asked for when an open month needs them.
     *
     * @throws Exceptions\MonthCannotBePlanned when an open month splits by income and a member has no income in force then
     */
    public static function of(CostMonth $month, ?Collection $incomes = null): MonthView
    {
        $baseCurrency = $month->household->base_currency;
        $parties = MonthParties::ofMonth($month);
        $incomeShares = null;
        $partnerRatio = function (SplitRule $rule) use (&$incomeShares, &$incomes, $parties, $month): string {
            if ($rule === SplitRule::IncomeShare) {
                $incomeShares ??= $parties->incomeShares($incomes ??= $parties->incomes(), $month->month);
            }

            return $rule->partnerRatio($incomeShares ?? [], $parties->partner->id);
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

            $share = $line->partner_ratio !== null && $line->partner_part_minor !== null
                ? self::frozenShare($counted, $savings, $line->partner_ratio, $line->partner_part_minor)
                : SplitCalculator::lineShare($counted, $savings, $line->split_rule, $partnerRatio($line->split_rule));

            $views[] = self::lineView($line, $base, $savings, $share);
            $shares[] = $share;
            $total = $total->plus($counted);
            $fromSavings = $fromSavings->plus($savings);
            $pending += $base instanceof Money ? 0 : 1;
        }

        $override = $month->transfer_override_minor === null ? null : Money::of($month->transfer_override_minor, $baseCurrency);

        return new MonthView(
            $month->month,
            $month->status,
            $month->payer_id,
            $month->partner_id,
            self::totals($month, $shares, $total, $fromSavings, $override)->withPendingConversions($pending),
            $views,
            $month->transfer_received_at,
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

    private static function frozenShare(Money $base, Money $savings, string $ratio, int $partnerPartMinor): LineShare
    {
        $shared = $base->minus($savings);
        $partnerPart = Money::of($partnerPartMinor, $base->currency);

        return new LineShare($shared, $partnerPart, $shared->minus($partnerPart), $ratio);
    }

    /**
     * @param  list<LineShare>  $shares
     */
    private static function totals(CostMonth $month, array $shares, Money $total, Money $fromSavings, ?Money $override): MonthTotals
    {
        $household = $month->household;

        if ($month->shared_total_minor === null || $month->calculated_transfer_minor === null) {
            return SplitCalculator::monthTotals(
                $shares,
                $total,
                $fromSavings,
                Money::of($household->partner_rounding_minor, $household->base_currency),
                $override,
                $month->transfer_override_reason,
            );
        }

        $shared = Money::of($month->shared_total_minor, $household->base_currency);
        $calculated = Money::of($month->calculated_transfer_minor, $household->base_currency);
        $transfer = $override ?? $calculated;
        $partnerParts = Money::zero($household->base_currency);

        foreach ($shares as $share) {
            $partnerParts = $partnerParts->plus($share->partnerPart);
        }

        return new MonthTotals(
            total: $total,
            fromSavings: $fromSavings,
            shared: $shared,
            partnerParts: $partnerParts,
            calculatedTransfer: $calculated,
            transfer: $transfer,
            payerRemainder: $shared->minus($transfer),
            overrideReason: $override instanceof Money ? $month->transfer_override_reason : null,
            override: $override,
        );
    }

    private static function lineView(CostMonthLine $line, ?Money $base, Money $savings, LineShare $share): MonthLineView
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
            invoiceId: $line->invoice_import_id,
            invoiceName: $line->invoiceImport?->original_name,
            actualFromMortgage: $line->actual_from_mortgage,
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
