<?php

declare(strict_types=1);

use App\Costs\SplitRule;
use App\Utilities\UtilityKind;

it('gives the partner half of an equal split whatever the incomes are', function (): void {
    expect(SplitRule::Equal->partnerRatio([1 => '0.7000000000', 2 => '0.3000000000'], 2))->toBe('0.5000000000');
});

it('gives the partner the income share of an income share split', function (): void {
    $shares = [1 => '0.7000000000', 2 => '0.3000000000'];

    expect(SplitRule::IncomeShare->partnerRatio($shares, 2))->toBe('0.3000000000')
        ->and(SplitRule::IncomeShare->partnerRatio($shares, 1))->toBe('0.7000000000');
});

it('has the stored values of the rules and utility kinds', function (): void {
    expect(SplitRule::IncomeShare->value)->toBe('income_share')
        ->and(SplitRule::Equal->value)->toBe('equal')
        ->and(UtilityKind::Electricity->value)->toBe('electricity')
        ->and(UtilityKind::Metered->value)->toBe('metered');
});
