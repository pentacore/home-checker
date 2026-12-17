<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What the amortisation requirement asks of the household on a day, worked out from its own data: guidance, not a lender's
 * decision.
 *
 * Money is in the household's base currency; percents are strings with two decimals. `ltvPercent` is the loan to value
 * rounded up to two decimals (so a value shown above a band's edge is above it). `crossings` are the months ahead, in the
 * baseline, in which the loan to value passes the edge of a band; `warnings` are machine keys (`no_valuation`, `no_rule`,
 * `below_requirement`, `crossing_ahead`, `valuation_old`).
 */
final readonly class AmortisationStatus
{
    /**
     * @param  list<array{month: string, threshold: string, new_required_percent: string}>  $crossings
     * @param  list<string>  $warnings
     */
    public function __construct(
        public ?Money $valuation,
        public ?CarbonImmutable $valuationDate,
        public Money $currentCredit,
        public ?string $ltvPercent,
        public ?Money $peakCredit,
        public string $requiredPercent,
        public Money $requiredYearly,
        public Money $plannedYearly,
        public Money $shortfallYearly,
        public bool $exempt,
        public array $crossings,
        public array $warnings,
    ) {}
}
