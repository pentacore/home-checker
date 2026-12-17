<?php

declare(strict_types=1);

use App\Statistics\Figures;

it('gives the change in percent as a string rounded half up to two decimals', function (int $before, int $after, ?string $expected): void {
    expect(Figures::changePercent($before, $after))->toBe($expected);
})->with([
    'no before amount' => [0, 500, null],
    'no change' => [100, 100, '0.00'],
    'an increase' => [100000, 125000, '25.00'],
    'a decrease' => [50000, 40000, '-20.00'],
    'everything gone' => [30000, 0, '-100.00'],
    'rounds up at half' => [8, 9, '12.50'],
    'half up on the third decimal' => [2000, 2001, '0.05'],
    'half up of a negative moves away from zero' => [2000, 1999, '-0.05'],
    'a third' => [3, 4, '33.33'],
    'two thirds' => [3, 5, '66.67'],
    'below half a hundredth stays' => [100000, 100004, '0.00'],
    'beyond a float' => [9007199254740993, 9007199254740994, '0.00'],
]);

it('averages minor units rounded half up', function (): void {
    expect(Figures::average([]))->toBeNull()
        ->and(Figures::average([100]))->toBe(100)
        ->and(Figures::average([100, 101]))->toBe(101)
        ->and(Figures::average([1, 1, 2]))->toBe(1)
        ->and(Figures::average([1, 2, 2]))->toBe(2)
        ->and(Figures::average([0, 0]))->toBe(0);
});
