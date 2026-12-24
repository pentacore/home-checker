<?php

declare(strict_types=1);

namespace App\Households;

use App\Costs\CostMonth;
use App\Costs\CostMonthMember;
use App\Costs\Exceptions\MonthCannotBePlanned;
use App\Costs\HouseholdParticipants;
use App\Costs\MemberTransfer;
use App\Costs\MonthPlanner;
use App\Costs\MonthSplit;
use App\Costs\MonthStatus;
use App\Costs\Participant;
use App\Costs\StoredMonthView;
use App\Currency\RateUnavailable;
use App\Models\User;
use App\Money\AmountTooLarge;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * What one member transfers to the payer, month by month: their own amount and nothing it is made of, so it can be shown
 * to a contributor.
 *
 * An amount that is known without the others (an override, a frozen or a fixed amount) is always given. An `amount` of null
 * means that the month is not ready: a share has to be calculated, and someone lacks an income, or an exchange rate cannot
 * be had or is still waited for. The reason is never given, since it names people and costs.
 *
 * @phpstan-type OwnTransfer array{month: CarbonImmutable, status: MonthStatus, payer: string, amount: Money|null, receivedAt: CarbonImmutable|null}
 */
final class OwnTransfers
{
    /** How many months are listed at most, the current one included. */
    public const int MONTHS = 24;

    /**
     * The current month, planned when it is not opened, and the stored months the member takes part in, latest first. A
     * month they pay the bills of, or do not contribute to, is not listed; nor is a planned month without a payer.
     *
     * @return list<OwnTransfer>
     */
    public static function of(User $member): array
    {
        $household = $member->householdOrFail();
        $current = CarbonImmutable::now()->startOfMonth();

        // One look at the stored months, the current one included also when the member is not in it: a month that is opened
        // at this moment is then either stored or planned here, never both.
        $stored = $household->costMonths()
            ->with([...StoredMonthView::RELATIONS, 'lines.invoiceImport:id,original_name'])
            ->where(fn (Builder $months) => $months
                ->where('month', $current->toDateString())
                ->orWhereHas('participants', fn (Builder $participants) => $participants->where('user_id', $member->id)))
            ->orderByDesc('month')
            ->limit(self::MONTHS + 1)
            ->get();

        $planned = $stored->contains(fn (CostMonth $month): bool => $month->month->isSameDay($current)) ? null : self::planned($household, $member, $current);
        $transfers = $planned === null ? [] : [$planned];

        // Of whoever is in the months, also someone who has left the household since: read once for all of them.
        $people = $stored->flatMap(fn (CostMonth $month): array => [$month->payer_id, ...$month->participants->pluck('user_id')->all()])->unique();
        $incomes = MemberIncome::query()->whereIn('user_id', $people)->get();

        foreach ($stored as $month) {
            $own = $month->participants->firstWhere('user_id', $member->id);

            if (! $own instanceof CostMonthMember) {
                continue;
            }

            $transfers[] = [
                'month' => $month->month,
                'status' => $month->status,
                'payer' => $month->payer->name,
                'amount' => $own->toParticipant($household->base_currency)->known()
                    ?? self::calculated($member, fn (): MonthSplit => StoredMonthView::of($month, $incomes)->split),
                'receivedAt' => $own->received_at,
            ];
        }

        return array_slice($transfers, 0, self::MONTHS);
    }

    /**
     * @return OwnTransfer|null
     */
    private static function planned(Household $household, User $member, CarbonImmutable $month): ?array
    {
        try {
            $parties = HouseholdParticipants::for($household)->inMonth($month);
        } catch (MonthCannotBePlanned) {
            // No payer: there is nobody to transfer to.
            return null;
        }

        $own = array_find($parties->participants, fn (Participant $participant): bool => $participant->userId === $member->id);

        if (! $own instanceof Participant) {
            return null;
        }

        return [
            'month' => $month,
            'status' => MonthStatus::Planned,
            'payer' => $parties->payer->name,
            'amount' => $own->known() ?? self::calculated($member, fn (): MonthSplit => MonthPlanner::for($household)->plan($month)->split),
            'receivedAt' => null,
        ];
    }

    /**
     * The share of the member by the split of a month; null when the month is not ready.
     *
     * @param  Closure(): MonthSplit  $split
     */
    private static function calculated(User $member, Closure $split): ?Money
    {
        try {
            $split = $split();
        } catch (MonthCannotBePlanned|RateUnavailable|AmountTooLarge|CurrencyMismatch) {
            return null;
        }

        // A cost that waits for its exchange rate counts as nothing, so the share would be too low.
        if ($split->pendingConversions > 0) {
            return null;
        }

        return array_find($split->transfers, fn (MemberTransfer $transfer): bool => $transfer->userId === $member->id)?->effective;
    }
}
