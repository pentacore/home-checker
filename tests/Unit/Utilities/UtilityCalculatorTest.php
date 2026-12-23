<?php

declare(strict_types=1);

use App\Money\Money;
use App\Utilities\ElectricityInputs;
use App\Utilities\MeteredInputs;
use App\Utilities\UtilityCalculator;
use App\Utilities\UtilityKind;

it('rounds the electricity retail part to a whole krona and adds the grid fee', function (): void {
    // (66.79 + 7.01 + 6.9) öre = 80.70 öre/kWh; 0.807 kr x 192.404 kWh x 1.25 = 194.08 kr, so 194 kr.
    $first = UtilityCalculator::total(
        UtilityKind::Electricity,
        new ElectricityInputs(spotOre: '66.79', variableOre: '7.01', markupOre: '6.9', kwh: '192.404', gridFeeMinor: 25000),
        'SEK',
    );

    // The second month: 87.25 + 8.58 + 6.9 = 102.73 öre/kWh; 1.0273 kr x 323.63 kWh x 1.25 = 415.59 kr, so 416 kr.
    $second = UtilityCalculator::total(
        UtilityKind::Electricity,
        new ElectricityInputs(spotOre: '87.25', variableOre: '8.58', markupOre: '6.9', kwh: '323.63', gridFeeMinor: 39800),
        'SEK',
    );

    expect($first->minor)->toBe(44400)
        ->and($first->currency)->toBe('SEK')
        ->and($second->minor)->toBe(81400);
});

it('splits a total into the electricity and what was paid per kWh', function (string $kwh, int $gridFee, int $total, int $electricity, ?string $paid): void {
    $inputs = new ElectricityInputs('66.79', '7.01', '6.9', $kwh, $gridFee);

    expect(UtilityCalculator::electricityPart($inputs, Money::of($total, 'SEK')))->toEqual(Money::of($electricity, 'SEK'))
        ->and(UtilityCalculator::paidOrePerKwh($inputs, Money::of($total, 'SEK')))->toBe($paid);
})->with([
    // 444 kr / 192.404 kWh = 2.30764 kr.
    'rounded down' => ['192.404', 25000, 44400, 19400, '230.76'],
    // 814 kr / 323.63 kWh = 2.51522 kr.
    'second month' => ['323.63', 39800, 81400, 41600, '251.52'],
    // 1 299 kr / 346.587 kWh = 3.74798 kr.
    'rounded up' => ['346.587', 41700, 129900, 88200, '374.80'],
    'half up' => ['8', 0, 101, 101, '12.63'],
    'nothing used' => ['0.000', 25000, 25000, 0, null],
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
    $electricity = UtilityCalculator::total(UtilityKind::Electricity, new ElectricityInputs('66.79', '7.01', '6.9', '0', 0), 'SEK');
    $metered = UtilityCalculator::total(UtilityKind::Metered, new MeteredInputs(10960, '0'), 'SEK');

    expect($electricity->isZero())->toBeTrue()
        ->and($metered->isZero())->toBeTrue();
});

it('keeps the grid fee when nothing was used', function (): void {
    $total = UtilityCalculator::total(UtilityKind::Electricity, new ElectricityInputs('66.79', '7.01', '6.9', '0.000', 25000), 'SEK');

    expect($total->minor)->toBe(25000);
});

it('refuses inputs that do not belong to the kind', function (): void {
    UtilityCalculator::total(UtilityKind::Metered, new ElectricityInputs('1', '1', '1', '1', 0), 'SEK');
})->throws(InvalidArgumentException::class);

it('round-trips its inputs through arrays', function (): void {
    $electricity = ['spot_ore' => '66.79', 'variable_ore' => '7.01', 'markup_ore' => '6.9', 'kwh' => '192.404', 'grid_fee_minor' => 25000];
    $metered = ['unit_price_minor' => 10960, 'quantity' => '12.5'];

    expect(ElectricityInputs::fromArray($electricity)->toArray())->toBe($electricity)
        ->and(MeteredInputs::fromArray($metered)->toArray())->toBe($metered)
        ->and(fn (): ElectricityInputs => ElectricityInputs::fromArray([...$electricity, 'kwh' => 192.4]))->toThrow(InvalidArgumentException::class)
        ->and(fn (): ElectricityInputs => ElectricityInputs::fromArray([...$electricity, 'spot_ore' => '-1']))->toThrow(InvalidArgumentException::class)
        ->and(fn (): MeteredInputs => MeteredInputs::fromArray(['unit_price_minor' => 1]))->toThrow(InvalidArgumentException::class);
});
