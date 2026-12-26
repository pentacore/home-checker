<?php

declare(strict_types=1);

namespace App\Personal\Overview;

use App\Money\Money;
use App\Personal\Expenses\CardCover;
use App\Personal\PersonalMonthView;
use SensitiveParameter;

/**
 * How much of what is paid to each card is purchases that are written down already.
 *
 * When a payment is not known, neither is what waits after it. A later bill is unknown for that only as far as it matters: it is
 * worked out with nothing paid and with everything paid, and is known where the two agree.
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
     */
    public static function of(#[SensitiveParameter] array $purchases, #[SensitiveParameter] array $views): self
    {
        $covered = [];
        $unknown = [];

        foreach ($purchases as $card => $bought) {
            [$payments, $lacking] = self::payments($card, $views);
            $least = CardCover::of($bought, [...$payments, ...array_fill_keys(array_keys($lacking), PHP_INT_MAX)]);
            $most = CardCover::of($bought, [...$payments, ...array_fill_keys(array_keys($lacking), 0)]);

            foreach (array_keys($payments) as $month) {
                if ($least[$month] === $most[$month]) {
                    $covered[$card][$month] = $least[$month];
                } else {
                    $before = array_filter($lacking, fn (string $lacks): bool => $lacks < $month, ARRAY_FILTER_USE_KEY);
                    $unknown[$card][$month] = array_values(array_unique($before, SORT_REGULAR));
                }
            }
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
