<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Currency\CurrencyConverter;
use App\Households\HouseholdParts;
use App\Models\User;
use App\Personal\Expenses\MonthSpending;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * One person's months: a closed one as it was frozen, an open one and those to come calculated each time. Nothing is
 * written or locked, but a rate that is fetched is kept for everyone.
 *
 * It does not ask who is looking: that is for whoever calls it.
 */
final class PersonalMonths
{
    /** How many months are planned after the current one. */
    public const int COMING = 12;

    /**
     * The month a date is in; null for one that is neither stored nor can be opened.
     */
    public static function show(User $owner, CarbonImmutable $month): ?PersonalMonthView
    {
        $first = $month->startOfMonth();
        $stored = $owner->personalMonths()->with(['lines.payment', 'lines.debt'])->where('month', $first->toDateString())->first();

        if (! $stored instanceof PersonalMonth && ! self::isOpenable($owner, $first)) {
            return null;
        }

        $household = HouseholdParts::of($owner, [$first])[$first->format('Y-m')];
        $spending = MonthSpending::for($owner, $first, $first)->in($first);

        if ($stored?->status === MonthStatus::Closed) {
            return PersonalMonthView::frozen($stored, $household, $spending);
        }

        $calculator = self::calculator($owner);

        return $stored instanceof PersonalMonth
            ? $calculator->open($stored, $household, $spending)
            : $calculator->planned($first, $owner->householdOrFail()->base_currency, $household, $spending);
    }

    /**
     * The month a date is in.
     *
     * @throws ModelNotFoundException when it is neither stored nor can be opened
     */
    public static function showOrFail(User $owner, CarbonImmutable $month): PersonalMonthView
    {
        return self::show($owner, $month) ?? throw new ModelNotFoundException()->setModel(PersonalMonth::class);
    }

    /**
     * Every month there is something to `show()` for but those to come, the latest first: the opened ones, and as `Planned`
     * those that can be opened.
     *
     * @return list<array{month: CarbonImmutable, status: MonthStatus}>
     */
    public static function listed(User $owner): array
    {
        $months = [
            ...array_map(fn (PersonalMonth $month): array => ['month' => $month->month, 'status' => $month->status], self::stored($owner)),
            ...array_map(fn (CarbonImmutable $month): array => ['month' => $month, 'status' => MonthStatus::Planned], self::openable($owner)),
        ];
        usort($months, fn (array $a, array $b): int => $b['month'] <=> $a['month']);

        return $months;
    }

    /**
     * The 12 months after the current one, the nearest first. The queries are the same however many there are.
     *
     * @return list<PersonalMonthView>
     */
    public static function coming(User $owner): array
    {
        $current = CarbonImmutable::now()->startOfMonth();
        $months = array_map(fn (int $offset): CarbonImmutable => $current->addMonths($offset), range(1, self::COMING));
        $baseCurrency = $owner->householdOrFail()->base_currency;
        $households = HouseholdParts::of($owner, $months);
        $spending = MonthSpending::for($owner, $months[0], $months[self::COMING - 1]);
        $calculator = self::calculator($owner);

        return array_map(fn (CarbonImmutable $month): PersonalMonthView => $calculator->planned($month, $baseCurrency, $households[$month->format('Y-m')], $spending->in($month)), $months);
    }

    /**
     * The months the person has opened, the latest first.
     *
     * @return list<PersonalMonth>
     */
    public static function stored(User $owner): array
    {
        return array_values($owner->personalMonths()->orderByDesc('month')->get()->all());
    }

    /**
     * The months that can be opened, the latest first: the current one, and those missed since the first the person opened.
     *
     * @return list<CarbonImmutable>
     */
    public static function openable(User $owner): array
    {
        $stored = $owner->personalMonths()->orderBy('month')->get(['month'])->map(fn (PersonalMonth $month): string => $month->month->toDateString())->all();
        $month = CarbonImmutable::now()->startOfMonth();
        $first = $stored[0] ?? $month->toDateString();
        $openable = [];

        while ($month->toDateString() >= $first) {
            if (! in_array($month->toDateString(), $stored, true)) {
                $openable[] = $month;
            }

            $month = $month->subMonth();
        }

        return $openable;
    }

    /**
     * Whether a first day of a month is one of the `openable()` ones.
     */
    public static function isOpenable(User $owner, CarbonImmutable $first): bool
    {
        return array_any(self::openable($owner), fn (CarbonImmutable $month): bool => $month->isSameDay($first));
    }

    private static function calculator(User $owner): MonthCalculator
    {
        return MonthCalculator::for($owner, new PersonalRates(resolve(CurrencyConverter::class)));
    }
}
