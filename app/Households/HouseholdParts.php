<?php

declare(strict_types=1);

namespace App\Households;

use App\Costs\CostMonth;
use App\Costs\CostMonthMember;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\HouseholdParticipants;
use App\Costs\MonthLineView;
use App\Costs\MonthPlanner;
use App\Costs\MonthStatus;
use App\Costs\MonthView;
use App\Costs\Participant;
use App\Costs\StoredMonthView;
use App\Currency\RateUnavailable;
use App\Models\User;
use App\Money\AmountTooLarge;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use OverflowException;

/**
 * What a member carries of the household's costs, for any months: what is left for the payer after the transfers, and the
 * transfer in effect for everyone else. A stored month is read as it is stored, with the payer and the people it has;
 * every other month is planned from the rules. Nothing is written or locked.
 *
 * Each month is answered on its own: one that cannot be worked out is `NotReady` and the others keep their figures.
 */
final class HouseholdParts
{
    /**
     * @param  list<CarbonImmutable>  $months  Any date in each month; the queries are the same however many there are.
     * @return array<string, HouseholdPart> By month (`Y-m`), in the order asked for.
     */
    public static function of(User $member, array $months): array
    {
        if ($months === []) {
            return [];
        }

        $household = $member->householdOrFail();
        $firsts = array_map(fn (CarbonImmutable $month): CarbonImmutable => $month->startOfMonth(), $months);

        $stored = $household->costMonths()
            ->with(StoredMonthView::LIST_RELATIONS)
            ->whereIn('month', array_map(fn (CarbonImmutable $month): string => $month->toDateString(), $firsts))
            ->get()
            ->keyBy(fn (CostMonth $month): string => $month->month->format('Y-m'));
        $incomes = StoredMonthView::incomesFor($stored);
        $participants = null;
        $planner = null;
        $parts = [];

        foreach ($firsts as $month) {
            $key = $month->format('Y-m');
            $storedMonth = $stored->get($key);

            if ($storedMonth instanceof CostMonth) {
                $parts[$key] = self::stored($storedMonth, $member, fn (): MonthView => StoredMonthView::of($storedMonth, $incomes));

                continue;
            }

            $participants ??= HouseholdParticipants::for($household);
            // One planner for every month, made when the first one has to be calculated.
            $parts[$key] = self::planned($participants, $month, $member, function () use (&$planner, $household, $month): MonthView {
                $planner ??= MonthPlanner::for($household);

                return MonthView::fromPlanned($planner->plan($month));
            });
        }

        return $parts;
    }

    /**
     * A month as it is calculated, or null when it is not ready: someone lacks an income, or an exchange rate cannot be
     * had or is still waited for, or an amount is too large to count. A cost that waits for its rate counts as nothing, so
     * every figure would be too low.
     *
     * @param  Closure(): MonthView  $view
     */
    public static function ready(Closure $view): ?MonthView
    {
        try {
            $month = $view();
        } catch (MonthCannotBePlanned|RateUnavailable|AmountTooLarge|CurrencyMismatch|OverflowException) {
            return null;
        }

        return $month->split->pendingConversions > 0 ? null : $month;
    }

    /**
     * @param  Closure(): MonthView  $view
     */
    private static function stored(CostMonth $month, User $member, Closure $view): HouseholdPart
    {
        $own = $month->participants->firstWhere('user_id', $member->id);

        return self::part(
            $member,
            $month->payer_id,
            $own instanceof CostMonthMember ? $own->toParticipant($month->household->base_currency) : null,
            $view,
            stored: true,
            closed: $month->status === MonthStatus::Closed,
        );
    }

    /**
     * @param  Closure(): MonthView  $view
     */
    private static function planned(HouseholdParticipants $participants, CarbonImmutable $month, User $member, Closure $view): HouseholdPart
    {
        try {
            $parties = $participants->inMonth($month);
        } catch (MonthCannotBePlanned) {
            // Without a payer nobody can say who carries what, which is not the same as taking no part.
            return new HouseholdPart(HouseholdPartState::NotReady, null, incomplete: false, stored: false, closed: false);
        }

        return self::part(
            $member,
            $parties->payer->id,
            array_find($parties->participants, fn (Participant $participant): bool => $participant->userId === $member->id),
            $view,
            stored: false,
            closed: false,
        );
    }

    /**
     * @param  Participant|null  $own  The member as a contributor of the month.
     * @param  Closure(): MonthView  $view  The month calculated; called only when the amount is not known without it.
     */
    private static function part(User $member, int $payerId, ?Participant $own, Closure $view, bool $stored, bool $closed): HouseholdPart
    {
        $isPayer = $payerId === $member->id;

        if (! $isPayer && ! $own instanceof Participant) {
            return new HouseholdPart(HouseholdPartState::NoPart, null, incomplete: false, stored: $stored, closed: $closed);
        }

        $known = $isPayer ? null : $own->known();

        if ($known instanceof Money) {
            return new HouseholdPart(HouseholdPartState::Amount, $known, incomplete: false, stored: $stored, closed: $closed);
        }

        $month = self::ready($view);
        $amount = $isPayer ? $month?->split->payerRemainder : $month?->split->transferOf($member->id)?->effective;

        if (! $month instanceof MonthView || ! $amount instanceof Money) {
            return new HouseholdPart(HouseholdPartState::NotReady, null, incomplete: false, stored: $stored, closed: $closed);
        }

        return new HouseholdPart(
            HouseholdPartState::Amount,
            $amount,
            incomplete: array_any($month->lines, fn (MonthLineView $line): bool => $line->basis === 'no_data'),
            stored: $stored,
            closed: $closed,
        );
    }
}
