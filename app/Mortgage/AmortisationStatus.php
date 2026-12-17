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
 * rounded up to two decimals (so a value shown above a band's edge is above it). `crossings` are the months ahead in which
 * the baseline's credit, against the unchanged valuation the loan to value uses today, enters a band that requires another
 * percent (at most 24); the app does not predict a revaluation, and an estimate or an assumed growth never counts.
 * `warnings` are machine keys: `no_valuation`, `no_rule` (no rule in force), `no_band` (the rules in force are incomplete: no band
 * covers the loan to value, or none starts at 0, so the requirement may be missing), `below_requirement`, `crossing_ahead`
 * (the first crossing is within twelve months) and `valuation_old` (the valuation is five years old, so a revaluation may be allowed: earlier only after a considerable change in market value
 * for reasons other than general price trends).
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
