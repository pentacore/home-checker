<?php

declare(strict_types=1);

namespace App\Households;

use App\Models\User;
use App\Money\CurrencyMismatch;
use App\Money\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Each member's share of the household income for a month, which splits the costs
 * that follow "by income share".
 */
final class IncomeShare
{
    private const int SCALE = 10;

    /** Half a unit in the last place of SCALE decimals. */
    private const string HALF_UNIT = '0.00000000005';

    /**
     * Ratios as decimal strings with ten decimals, keyed by user id. Each member's income
     * is the one in force on the first day of the month, and the ratios sum to exactly
     * `1.0000000000` with none below zero: all but the last member (by id) are rounded half
     * up, and the last takes what is left.
     *
     * @return array<int, string>
     *
     * @throws IncomeShareUnavailable when a member has no income in force, or the incomes total zero
     * @throws CurrencyMismatch when the members' incomes are in different currencies
     */
    public static function forMonth(Household $household, CarbonInterface $month): array
    {
        $members = $household->members()->orderBy('id')->get();
        $incomes = MemberIncome::query()->whereIn('user_id', $members->modelKeys())->get();

        return self::fromIncomes($members, $incomes, $month);
    }

    /**
     * The ratios of `forMonth` from incomes that are already loaded, for a caller that asks about many months and
     * should not query for each. Nothing here touches the database.
     *
     * @param  Collection<int, User>  $members  The household's members, in id order.
     * @param  Collection<int, MemberIncome>  $incomes  Every income version of those members, any month.
     * @return array<int, string>
     *
     * @throws IncomeShareUnavailable when a member has no income in force, or the incomes total zero
     * @throws CurrencyMismatch when the members' incomes are in different currencies
     */
    public static function fromIncomes(Collection $members, Collection $incomes, CarbonInterface $month): array
    {
        $firstDay = $month->copy()->startOfMonth();
        $day = $firstDay->toDateString();

        /** @var array<int, Money> $amounts */
        $amounts = [];
        foreach ($members as $member) {
            $income = self::inForce($incomes, $member, $day);
            if (! $income instanceof MemberIncome) {
                throw IncomeShareUnavailable::noIncome($member, $firstDay);
            }

            $amounts[$member->id] = $income->amount;
        }

        if ($amounts === []) {
            return [];
        }

        $currency = reset($amounts)->currency;
        $total = '0';
        foreach ($amounts as $amount) {
            if ($amount->currency !== $currency) {
                throw CurrencyMismatch::between($currency, $amount->currency);
            }

            $total = bcadd($total, (string) $amount->minor, 0);
        }

        if (bccomp($total, '0', 0) === 0) {
            throw IncomeShareUnavailable::zeroTotal($firstDay);
        }

        $ratios = [];
        $assigned = '0';
        $lastId = array_key_last($amounts);
        foreach ($amounts as $userId => $amount) {
            $ratio = $userId === $lastId
                ? bcsub('1', $assigned, self::SCALE)
                : self::roundHalfUp(bcdiv((string) $amount->minor, $total, self::SCALE + 10));

            $assigned = bcadd($assigned, $ratio, self::SCALE);
            $ratios[$userId] = $ratio;
        }

        // With three members or more the rounded shares can pass 1 by a few units of the last decimal when the last
        // income is next to nothing. The largest share gives them back, so that nobody has a share below zero.
        if (bccomp($ratios[$lastId], '0', self::SCALE) < 0) {
            $largest = array_key_first($ratios);

            foreach ($ratios as $userId => $ratio) {
                $largest = bccomp($ratio, $ratios[$largest], self::SCALE) > 0 ? $userId : $largest;
            }

            $ratios[$largest] = bcadd($ratios[$largest], $ratios[$lastId], self::SCALE);
            $ratios[$lastId] = '0.0000000000';
        }

        return $ratios;
    }

    /**
     * The income version in force on a day: the member's latest one that starts on or before it.
     *
     * @param  Collection<int, MemberIncome>  $incomes
     */
    private static function inForce(Collection $incomes, User $member, string $day): ?MemberIncome
    {
        $inForce = null;

        foreach ($incomes as $income) {
            if ($income->user_id !== $member->id || $income->valid_from->toDateString() > $day) {
                continue;
            }

            if (! $inForce instanceof MemberIncome || $income->valid_from->toDateString() > $inForce->valid_from->toDateString()) {
                $inForce = $income;
            }
        }

        return $inForce;
    }

    /**
     * Round a non-negative decimal string half up to SCALE decimals.
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private static function roundHalfUp(string $value): string
    {
        return bcadd($value, self::HALF_UNIT, self::SCALE);
    }
}
