<?php

declare(strict_types=1);

namespace App\Households;

use App\Costs\ContributionKind;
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
 * An `amount` of null means that the month is not ready: it cannot be worked out now (someone on a share has no income in
 * force, an exchange rate cannot be had) or, for a share, a cost still waits for its exchange rate and would count as
 * nothing. The reason is never given, since it names people and costs.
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
        $transfers = [];

        if ($household->costMonths()->where('month', $current->toDateString())->doesntExist()) {
            $planned = self::planned($household, $member, $current);
            $transfers = $planned === null ? [] : [$planned];
        }

        $months = $household->costMonths()
            ->with(StoredMonthView::RELATIONS)
            ->whereHas('participants', fn (Builder $participants) => $participants->where('user_id', $member->id))
            ->orderByDesc('month')
            ->limit(self::MONTHS - count($transfers))
            ->get();

        // Of whoever is in the months, also someone who has left the household since: read once for all of them.
        $people = $months->flatMap(fn (CostMonth $month): array => [$month->payer_id, ...$month->participants->pluck('user_id')->all()])->unique();
        $incomes = MemberIncome::query()->whereIn('user_id', $people)->get();

        foreach ($months as $month) {
            $transfers[] = [
                'month' => $month->month,
                'status' => $month->status,
                'payer' => $month->payer->name,
                'amount' => self::amount($member, fn (): MonthSplit => StoredMonthView::of($month, $incomes)->split),
                'receivedAt' => $month->participants->firstOrFail(fn (CostMonthMember $participant): bool => $participant->user_id === $member->id)->received_at,
            ];
        }

        return $transfers;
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

        if (! in_array($member->id, array_map(fn (Participant $participant): int => $participant->userId, $parties->participants), true)) {
            return null;
        }

        return [
            'month' => $month,
            'status' => MonthStatus::Planned,
            'payer' => $parties->payer->name,
            'amount' => self::amount($member, fn (): MonthSplit => MonthPlanner::for($household)->plan($month)->split),
            'receivedAt' => null,
        ];
    }

    /**
     * What the member transfers by the split of a month; null when the month is not ready.
     *
     * @param  Closure(): MonthSplit  $split
     */
    private static function amount(User $member, Closure $split): ?Money
    {
        try {
            $split = $split();
        } catch (MonthCannotBePlanned|RateUnavailable|AmountTooLarge|CurrencyMismatch) {
            return null;
        }

        $transfer = array_find($split->transfers, fn (MemberTransfer $transfer): bool => $transfer->userId === $member->id);

        if (! $transfer instanceof MemberTransfer) {
            return null;
        }

        $incomplete = $split->pendingConversions > 0
            && $transfer->kind === ContributionKind::Share
            && ! $transfer->override instanceof Money;

        return $incomplete ? null : $transfer->effective;
    }
}
