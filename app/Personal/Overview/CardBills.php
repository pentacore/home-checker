<?php

declare(strict_types=1);

namespace App\Personal\Overview;

use App\Money\Money;
use App\Personal\Expenses\CardCover;
use App\Personal\PersonalMonthView;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * How much of what is paid to each card is purchases that are written down already.
 *
 * When a payment is not known, neither is what waits after it. A later bill is unknown for that only as far as it matters: it is
 * worked out with nothing paid and with everything paid, and is known where the two agree.
 *
 * What still waits on a card when it becomes part of a collected debt waits there, for what is paid on that one.
 */
final readonly class CardBills
{
    /**
     * @param  array<string, array<string, int>>  $covered  by the id of the card and month (`Y-m`)
     * @param  array<string, array<string, list<Missing>>>  $unknown  the same, with why
     */
    private function __construct(
        #[SensitiveParameter] private array $covered,
        #[SensitiveParameter] private array $unknown,
    ) {}

    /**
     * @param  array<string, array<string, int>>  $purchases  by the id of the card and month, from the first one on
     * @param  array<string, PersonalMonthView>  $views  every month from the first purchase on that the person has, by month
     * @param  array<string, array{to: string, from: string}>  $moved  by the id of a debt that became part of another: the id of that one, and the first month (`Y-m`)
     */
    public static function of(#[SensitiveParameter] array $purchases, #[SensitiveParameter] array $views, #[SensitiveParameter] array $moved = []): self
    {
        $covered = [];
        $unknown = [];
        $carried = [];

        foreach ($purchases as $card => $bought) {
            [$payments, $lacking] = self::payments($card, $views);
            $why = array_map(fn (Missing $missing): array => [$missing], $lacking);
            [$covered[$card], $unknown[$card]] = self::cover([$bought, $bought], self::extremes($payments, $lacking), array_keys($payments), $why);

            if (isset($moved[$card])) {
                $waiting = array_map(fn (array $paid): int => CardCover::waiting($bought, $paid), self::extremes($payments, $lacking));
                $carried[$moved[$card]['to']][] = [
                    CarbonImmutable::parse($moved[$card]['from'].'-01')->subMonth()->format('Y-m'),
                    $waiting,
                    $waiting[0] === $waiting[1] ? [] : array_values($lacking),
                ];
            }
        }

        foreach ($carried as $debt => $cards) {
            [$payments, $lacking] = self::payments($debt, $views);
            $why = array_map(fn (Missing $missing): array => [$missing], $lacking);
            [$least, $most] = [[], []];

            // As bought in the month before the move, so that what is paid from the move on covers it.
            foreach ($cards as [$month, $waiting, $missing]) {
                $least[$month] = ($least[$month] ?? 0) + $waiting[0];
                $most[$month] = ($most[$month] ?? 0) + $waiting[1];
                $why[$month] = [...$why[$month] ?? [], ...$missing];
            }

            [$covered[$debt], $unknown[$debt]] = self::cover([$least, $most], self::extremes($payments, $lacking), array_keys($payments), $why);
        }

        return new self($covered, $unknown);
    }

    /**
     * The part of what is paid to a card in a month that is not to be counted again; null when that is not known.
     */
    public function coveredIn(string $id, #[SensitiveParameter] string $month): ?int
    {
        return isset($this->unknown[$id][$month]) ? null : $this->covered[$id][$month] ?? 0;
    }

    /**
     * Why it is not known.
     *
     * @return list<Missing>
     */
    public function missingFor(string $id, #[SensitiveParameter] string $month): array
    {
        return $this->unknown[$id][$month] ?? [];
    }

    /**
     * The payments with everything paid where one is not known, and with nothing.
     *
     * @param  array<string, int>  $payments
     * @param  array<string, Missing>  $lacking
     * @return array{array<string, int>, array<string, int>}
     */
    private static function extremes(#[SensitiveParameter] array $payments, #[SensitiveParameter] array $lacking): array
    {
        return [
            [...$payments, ...array_fill_keys(array_keys($lacking), PHP_INT_MAX)],
            [...$payments, ...array_fill_keys(array_keys($lacking), 0)],
        ];
    }

    /**
     * The covered part of each payment where it is the same when the least waits as when the most does, and why it is not known
     * in the other months.
     *
     * @param  array{array<string, int>, array<string, int>}  $bought  the least and the most, by month
     * @param  array{array<string, int>, array<string, int>}  $paid  as `extremes()` gives them
     * @param  list<string>  $months  those with a payment that is known
     * @param  array<string, list<Missing>>  $why  what is missing in each month
     * @return array{array<string, int>, array<string, list<Missing>>}
     */
    private static function cover(#[SensitiveParameter] array $bought, #[SensitiveParameter] array $paid, #[SensitiveParameter] array $months, #[SensitiveParameter] array $why): array
    {
        $least = CardCover::of($bought[0], $paid[0]);
        $most = CardCover::of($bought[1], $paid[1]);
        $covered = [];
        $unknown = [];

        foreach ($months as $month) {
            if ($least[$month] === $most[$month]) {
                $covered[$month] = $least[$month];
            } else {
                $before = array_filter($why, fn (string $lacks): bool => $lacks < $month, ARRAY_FILTER_USE_KEY);
                $unknown[$month] = array_values(array_unique(array_merge(...array_values($before)), SORT_REGULAR));
            }
        }

        return [$covered, $unknown];
    }

    /**
     * What is paid to a card in each month, and the months in which that is not known, with why.
     *
     * @param  array<string, PersonalMonthView>  $views
     * @return array{array<string, int>, array<string, Missing>}
     */
    private static function payments(string $id, #[SensitiveParameter] array $views): array
    {
        $payments = [];
        $lacking = [];

        foreach ($views as $month => $view) {
            if (in_array($id, $view->unknownDebts, true)) {
                $lacking[$month] = Missing::Debt;

                continue;
            }

            foreach ($view->lines as $line) {
                if ($line->debtId !== $id || ! $line->counts()) {
                    continue;
                }

                // A month has one line of a debt at the most.
                if ($line->base instanceof Money) {
                    $payments[$month] = $line->base->minor;
                } else {
                    $lacking[$month] = Missing::Rate;
                }
            }
        }

        return [$payments, $lacking];
    }
}
