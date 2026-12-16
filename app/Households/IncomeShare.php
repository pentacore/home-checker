<?php

declare(strict_types=1);

namespace App\Households;

use App\Money\CurrencyMismatch;
use App\Money\Money;
use Carbon\CarbonInterface;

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
     * `1.0000000000`: all but the last member (by id) are rounded half up, and the last
     * takes what is left.
     *
     * @return array<int, string>
     *
     * @throws IncomeShareUnavailable when a member has no income in force, or the incomes total zero
     * @throws CurrencyMismatch when the members' incomes are in different currencies
     */
    public static function forMonth(Household $household, CarbonInterface $month): array
    {
        $firstDay = $month->copy()->startOfMonth();

        $members = $household->members()->orderBy('id')->get();
        $incomes = MemberIncome::query()
            ->whereIn('user_id', $members->modelKeys())
            ->effectiveOn($firstDay)
            ->get()
            ->keyBy('user_id');

        /** @var array<int, Money> $amounts */
        $amounts = [];
        foreach ($members as $member) {
            $income = $incomes->get($member->id);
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

        return $ratios;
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
