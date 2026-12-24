<?php

declare(strict_types=1);

use App\Costs\SplitRule;
use App\Utilities\UtilityKind;

it('gives two people half each of an equal split whatever the incomes are', function (): void {
    expect(SplitRule::Equal->ratios([1 => '0.7000000000', 2 => '0.3000000000'], [1, 2], 1))->toBe([2 => '0.5000000000']);
});

it('gives everyone but the payer their income share of an income share split', function (): void {
    $shares = [1 => '0.5000000000', 2 => '0.3000000000', 3 => '0.2000000000'];

    expect(SplitRule::IncomeShare->ratios($shares, [1, 2, 3], 1))->toBe([2 => '0.3000000000', 3 => '0.2000000000'])
        ->and(SplitRule::IncomeShare->ratios($shares, [1, 2, 3], 2))->toBe([1 => '0.5000000000', 3 => '0.2000000000']);
});

it('has nobody to give a ratio when the payer is the only sharer', function (SplitRule $rule): void {
    expect($rule->ratios([1 => '1.0000000000'], [1], 1))->toBe([]);
})->with(SplitRule::cases());

it('has the stored values of the rules and utility kinds', function (): void {
    expect(SplitRule::IncomeShare->value)->toBe('income_share')
        ->and(SplitRule::Equal->value)->toBe('equal')
        ->and(UtilityKind::Electricity->value)->toBe('electricity')
        ->and(UtilityKind::Metered->value)->toBe('metered');
});
