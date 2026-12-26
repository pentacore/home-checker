<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Currency\CurrencyConverter;
use App\Models\User;
use App\Money\Money;
use App\Personal\PersonalRates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * All debts of one person and what they come to. A card that is ended, a debt that moved into another, and any other that is
 * paid off, is apart from the others.
 *
 * The sums are in the household's currency at the rates of today, and null when one of them is missing. It does not ask who is
 * looking: that is for whoever calls it.
 */
final readonly class DebtOverview
{
    /**
     * @param  list<DebtView>  $debts  in the order they were made
     * @param  list<DebtView>  $paidOff  in the order they were made
     * @param  Money|null  $thisMonth  what is paid this month: what was really paid, else what is planned
     * @param  CarbonImmutable|null  $debtFreeMonth  the last month any debt is paid, but for the cards in use; null when one never is paid off
     * @param  list<string>  $never  the names of the debts that are never paid off
     * @param  list<string>  $inUse  the names of the cards that `debtFreeMonth` leaves out
     */
    private function __construct(
        #[SensitiveParameter] public array $debts,
        #[SensitiveParameter] public array $paidOff,
        #[SensitiveParameter] public ?Money $left,
        #[SensitiveParameter] public ?Money $thisMonth,
        public ?CarbonImmutable $debtFreeMonth,
        #[SensitiveParameter] public array $never,
        #[SensitiveParameter] public array $inUse,
    ) {}

    /**
     * @param  bool  $isOwn  whether the owner looks
     * @param  bool  $tellsCategory  false for someone who may not know that there are any
     *
     * @throws ModelNotFoundException when the owner belongs to no household
     */
    public static function of(User $owner, bool $isOwn = true, bool $tellsCategory = true): self
    {
        $base = $owner->householdOrFail()->base_currency;
        $rates = new PersonalRates(resolve(CurrencyConverter::class));
        $forecasts = DebtForecasts::for($owner);
        $views = array_map(fn (PersonalDebt $debt): DebtView => DebtView::of($forecasts, $debt, $isOwn, $tellsCategory), $forecasts->debts());

        $debts = array_values(array_filter($views, fn (DebtView $view): bool => ! $view->isOver()));
        $never = array_filter($debts, fn (DebtView $view): bool => $view->forecast->outcome === DebtOutcome::Never);
        $inUse = array_filter($debts, fn (DebtView $view): bool => $view->isInUse());
        $names = fn (array $views): array => array_values(array_map(fn (DebtView $view): string => $view->debt->name, $views));
        $month = CarbonImmutable::now()->startOfMonth();

        return new self(
            $debts,
            array_values(array_filter($views, fn (DebtView $view): bool => $view->isOver())),
            self::sum(array_map(fn (DebtView $view): Money => $view->left(), $debts), $rates, $base),
            // Something may have been paid this month on one that is over too.
            self::sum(array_map(fn (DebtView $view): ?Money => $forecasts->countedIn($view->debt, $month), $views), $rates, $base),
            $never === [] ? self::lastPayment(array_filter($debts, fn (DebtView $view): bool => ! $view->isInUse()), $month) : null,
            $names($never),
            $names($inUse),
        );
    }

    /**
     * The last month from the present one on in which one of the debts is paid; null when nothing is to be paid on them.
     *
     * @param  array<int, DebtView>  $debts  that are all paid off some time
     */
    private static function lastPayment(#[SensitiveParameter] array $debts, CarbonImmutable $month): ?CarbonImmutable
    {
        $last = null;

        foreach ($debts as $view) {
            $payoff = $view->forecast->payoffMonth();
            // A card with no bill is paid off in its first month, without a payment.
            $isPaid = $payoff !== null && $payoff >= $month && $view->forecast->month($payoff)?->paidMinor > 0;
            $last = $isPaid && ($last === null || $payoff > $last) ? $payoff : $last;
        }

        return $last;
    }

    /**
     * @param  array<int, Money|null>  $amounts  null for one there is nothing of
     */
    private static function sum(#[SensitiveParameter] array $amounts, PersonalRates $rates, #[SensitiveParameter] string $base): ?Money
    {
        $sum = Money::zero($base);

        foreach (array_filter($amounts) as $amount) {
            $counted = $rates->count($amount, $base, CarbonImmutable::today());

            if (! $counted instanceof Money) {
                return null;
            }

            $sum = $sum->plus($counted);
        }

        return $sum;
    }
}
