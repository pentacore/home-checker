<?php

declare(strict_types=1);

use App\Money\Money;
use App\Utilities\ElectricityInputs;
use App\Utilities\MeteredInputs;
use App\Utilities\UtilityCalculator;
use App\Utilities\UtilityKind;

it('rounds the electricity retail part to a whole krona and adds the grid fee', function (): void {
    // (50.25 + 6.25 + 3.5) öre = 60 öre/kWh; 0.60 kr x 212.345 kWh x 1.25 = 159.26 kr, so 159 kr, and 210 kr for the grid.
    $first = UtilityCalculator::total(
        UtilityKind::Electricity,
        new ElectricityInputs(spotOre: '50.25', variableOre: '6.25', markupOre: '3.5', kwh: '212.345', gridFeeMinor: 21000),
        'SEK',
    );

    // The second month: 71.5 + 5 + 3.5 = 80 öre/kWh; 0.80 kr x 287.65 kWh x 1.25 = 287.65 kr, so 288 kr, and 309 kr for the grid.
    $second = UtilityCalculator::total(
        UtilityKind::Electricity,
        new ElectricityInputs(spotOre: '71.5', variableOre: '5', markupOre: '3.5', kwh: '287.65', gridFeeMinor: 30900),
        'SEK',
    );

    expect($first->minor)->toBe(36900)
        ->and($first->currency)->toBe('SEK')
        ->and($second->minor)->toBe(59700);
});

it('splits a total into the electricity and what was paid per kWh', function (string $kwh, int $gridFee, int $total, int $electricity, ?string $paid): void {
    $inputs = new ElectricityInputs('50.25', '6.25', '3.5', $kwh, $gridFee);

    expect(UtilityCalculator::electricityPart($inputs, Money::of($total, 'SEK')))->toEqual(Money::of($electricity, 'SEK'))
        ->and(UtilityCalculator::paidOrePerKwh($inputs, Money::of($total, 'SEK')))->toBe($paid);
})->with([
    // 369 kr / 212.345 kWh = 1.73774 kr.
    'rounded down' => ['212.345', 21000, 36900, 15900, '173.77'],
    // 597 kr / 287.65 kWh = 2.07544 kr.
    'second month' => ['287.65', 30900, 59700, 28800, '207.54'],
    // 1 050 kr / 331.275 kWh = 3.16957 kr.
    'rounded up' => ['331.275', 33300, 105000, 71700, '316.96'],
    'half up' => ['8', 0, 101, 101, '12.63'],
    'nothing used' => ['0.000', 21000, 21000, 0, null],
]);

it('rounds a half krona up', function (): void {
    $total = fn (string $kwh): int => UtilityCalculator::total(
        UtilityKind::Electricity,
        // 100 öre/kWh x 1.25 VAT: 0.4 kWh is exactly 0.50 kr.
        new ElectricityInputs(spotOre: '100', variableOre: '0', markupOre: '0', kwh: $kwh, gridFeeMinor: 0),
        'SEK',
    )->minor;

    expect($total('0.4'))->toBe(100)
        ->and($total('0.399'))->toBe(0)
        // 1.2 kWh is 1.50 kr and 1.1 kWh is 1.375 kr.
        ->and($total('1.2'))->toBe(200)
        ->and($total('1.1'))->toBe(100);
});

it('multiplies a metered price by the quantity', function (): void {
    $total = fn (int $price, string $quantity): int => UtilityCalculator::total(UtilityKind::Metered, new MeteredInputs($price, $quantity), 'SEK')->minor;

    expect($total(10960, '12.5'))->toBe(137000)
        // 3 minor x 0.5 = 1.5, rounded half up to a whole minor unit.
        ->and($total(3, '0.5'))->toBe(2)
        ->and($total(3, '0.499'))->toBe(1);
});

it('is zero for zero usage', function (): void {
    $electricity = UtilityCalculator::total(UtilityKind::Electricity, new ElectricityInputs('50.25', '6.25', '3.5', '0', 0), 'SEK');
    $metered = UtilityCalculator::total(UtilityKind::Metered, new MeteredInputs(10960, '0'), 'SEK');

    expect($electricity->isZero())->toBeTrue()
        ->and($metered->isZero())->toBeTrue();
});

it('keeps the grid fee when nothing was used', function (): void {
    $total = UtilityCalculator::total(UtilityKind::Electricity, new ElectricityInputs('50.25', '6.25', '3.5', '0.000', 21000), 'SEK');

    expect($total->minor)->toBe(21000);
});

it('refuses inputs that do not belong to the kind', function (): void {
    UtilityCalculator::total(UtilityKind::Metered, new ElectricityInputs('1', '1', '1', '1', 0), 'SEK');
})->throws(InvalidArgumentException::class);

it('round-trips its inputs through arrays', function (): void {
    $electricity = ['spot_ore' => '50.25', 'variable_ore' => '6.25', 'markup_ore' => '3.5', 'kwh' => '212.345', 'grid_fee_minor' => 21000];
    $metered = ['unit_price_minor' => 10960, 'quantity' => '12.5'];

    expect(ElectricityInputs::fromArray($electricity)->toArray())->toBe($electricity)
        ->and(MeteredInputs::fromArray($metered)->toArray())->toBe($metered)
        ->and(fn (): ElectricityInputs => ElectricityInputs::fromArray([...$electricity, 'kwh' => 212.3]))->toThrow(InvalidArgumentException::class)
        ->and(fn (): ElectricityInputs => ElectricityInputs::fromArray([...$electricity, 'spot_ore' => '-1']))->toThrow(InvalidArgumentException::class)
        ->and(fn (): MeteredInputs => MeteredInputs::fromArray(['unit_price_minor' => 1]))->toThrow(InvalidArgumentException::class);
});
