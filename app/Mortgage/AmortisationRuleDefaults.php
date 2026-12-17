<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Households\Household;
use Illuminate\Support\Facades\DB;

/**
 * The amortisation rules a new household starts with: the two generations of the Swedish requirement (the research file
 * `docs/superpowers/specs/2026-12-17-amortisation-research.md` has the sources). The 2018-2026 extra percent for a debt above
 * 4.5 times the income is not modelled: it was repealed, and the application tracks no debt-to-income.
 */
final class AmortisationRuleDefaults
{
    /**
     * Each generation: the day it begins, where it comes from, and its bands as `[edge, percent]`: the percent of the highest
     * credit required a year when the loan to value is above the edge (a band with an edge of zero covers the rest).
     *
     * @var list<array{valid_from: string, source: string, bands: list<array{string, string}>}>
     */
    public const array GENERATIONS = [
        ['valid_from' => '2016-06-01', 'source' => 'FFFS 2016:16', 'bands' => [['0.00', '0.00'], ['50.00', '1.00'], ['70.00', '2.00']]],
        ['valid_from' => '2026-04-01', 'source' => 'Lag (2026:226) 7 §', 'bands' => [['0.00', '0.00'], ['50.00', '1.00'], ['70.00', '2.00']]],
    ];

    /**
     * Makes the default rules, only when the household has no rule at all: a household that deleted some of them (or added its
     * own) keeps what it has, so the defaults never bring back a row that was removed. The unique index on the household, the
     * day and the edge is the backstop for two seeds at once.
     */
    public static function seed(Household $household): void
    {
        DB::transaction(function () use ($household): void {
            if ($household->amortisationRules()->exists()) {
                return;
            }

            foreach (self::GENERATIONS as $generation) {
                foreach ($generation['bands'] as [$edge, $percent]) {
                    $household->amortisationRules()->create([
                        'valid_from' => $generation['valid_from'],
                        'ltv_over_percent' => $edge,
                        'required_percent' => $percent,
                        'source' => $generation['source'],
                    ]);
                }
            }
        });
    }
}
