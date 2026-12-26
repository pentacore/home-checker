<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Currency\CurrencyConverter;
use App\Households\HouseholdPart;
use App\Households\HouseholdParts;
use App\Households\HouseholdPartState;
use App\Models\User;
use App\Personal\Expenses\MonthSpending;
use App\Personal\Expenses\SpendingOfMonth;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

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
     * Every month from one to another as `show()` has it, but for those before the first the person opened, and those to come as
     * `coming()` has them. The queries are the same however many there are, and a rate source that is out is asked once: the rates
     * of the other months are then missing too, but for those that are stored.
     *
     * A month without a household's part or spending given has its lines right and nothing else: what is left then lacks them.
     *
     * @param  CarbonImmutable  $from  The first day of a month, as `$to`.
     * @param  array<string, HouseholdPart>  $households  by month (`Y-m`)
     * @param  array<string, SpendingOfMonth>  $spending  by month (`Y-m`)
     * @return array<string, PersonalMonthView> by month (`Y-m`)
     */
    public static function between(User $owner, CarbonImmutable $from, CarbonImmutable $to, #[SensitiveParameter] array $households, #[SensitiveParameter] array $spending): array
    {
        $started = self::firstOpened($owner);

        if (! $started instanceof CarbonImmutable) {
            return [];
        }

        $baseCurrency = $owner->householdOrFail()->base_currency;
        $stored = $owner->personalMonths()
            ->with(['lines.payment', 'lines.debt'])
            ->whereBetween('month', [$from->toDateString(), $to->toDateString()])
            ->get()
            ->keyBy(fn (PersonalMonth $month): string => $month->month->format('Y-m'));
        $months = [];

        for ($month = $from->max($started); $month <= $to; $month = $month->addMonth()) {
            $months[$month->format('Y-m')] = $month;
        }

        $rates = new PersonalRates(resolve(CurrencyConverter::class), stopsAtOutage: true);
        $rates->loadStored($baseCurrency, array_values(array_map(MonthCalculator::rateDay(...), $months)));

        $calculator = MonthCalculator::for($owner, $rates);
        $none = new HouseholdPart(HouseholdPartState::NoPart, null, incomplete: false, stored: false, closed: false);

        foreach ($months as $key => $first) {
            $month = $stored->get($key);
            $household = $households[$key] ?? $none;
            $spent = $spending[$key] ?? SpendingOfMonth::nothing();

            $months[$key] = match (true) {
                ! $month instanceof PersonalMonth => $calculator->planned($first, $baseCurrency, $household, $spent),
                $month->status === MonthStatus::Closed => PersonalMonthView::frozen($month, $household, $spent),
                default => $calculator->open($month, $household, $spent),
            };
        }

        return $months;
    }

    /**
     * The first month the person opened, from which their months count; null when they have not started.
     */
    public static function firstOpened(User $owner): ?CarbonImmutable
    {
        return $owner->personalMonths()->oldest('month')->first(['month'])?->month;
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
