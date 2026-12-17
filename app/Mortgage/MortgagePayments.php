<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What the mortgage costs each month as the baseline projection has it: the interest plus the amortisation of every part
 * that is active in the month, which is the amount of the Loan line. A month with an actual for a part has the bank's figures
 * for it. Built from one projection, so asking about a thousand months costs no more than asking about one.
 *
 * A month where no part is active (before the mortgage starts, after it is paid off) has no payment: null.
 */
final readonly class MortgagePayments
{
    /**
     * @param  array<string, array{payment: int, parts: int, actuals: int}>  $months  By the first day of the month (`Y-m-d`): the payment, the parts that have a row in it and how many of them have an actual.
     */
    private function __construct(private array $months, private string $currency) {}

    /**
     * Projects the mortgage's baseline once and keeps what each month pays.
     */
    public static function forMortgage(Mortgage $mortgage): self
    {
        $projector = MortgageProjector::for($mortgage);

        return self::fromProjection($projector->project($projector->baseline()));
    }

    public static function fromProjection(Projection $projection): self
    {
        $months = [];

        foreach ($projection->months as $row) {
            $key = $row->month->toDateString();
            $months[$key] ??= ['payment' => 0, 'parts' => 0, 'actuals' => 0];
            $months[$key]['payment'] += $row->interest->minor + $row->amortisation->minor;
            $months[$key]['parts']++;
            $months[$key]['actuals'] += $row->actual ? 1 : 0;
        }

        return new self($months, $projection->currency);
    }

    /**
     * The baseline payment of one month, loading the mortgage's projection for it. To ask about several months, build the
     * payments once with `forMortgage()`.
     */
    public static function plannedFor(Mortgage $mortgage, CarbonImmutable $month): ?Money
    {
        return self::forMortgage($mortgage)->plannedIn($month);
    }

    /**
     * The payment of the month a date is in, or null when no part is active in it.
     */
    public function plannedIn(CarbonInterface $month): ?Money
    {
        $row = $this->months[$month->copy()->startOfMonth()->toDateString()] ?? null;

        return $row === null ? null : Money::of($row['payment'], $this->currency);
    }

    /**
     * What the bank was paid in the month a date is in, when every part that is active in it has an actual: then the month's
     * payment is the bank's figure and nothing in it is calculated. Null while a part is still to report, and when no part is
     * active.
     */
    public function actualIn(CarbonInterface $month): ?Money
    {
        $row = $this->months[$month->copy()->startOfMonth()->toDateString()] ?? null;

        return $row !== null && $row['actuals'] === $row['parts'] ? Money::of($row['payment'], $this->currency) : null;
    }
}
