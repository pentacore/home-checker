<?php

declare(strict_types=1);

use App\Costs\MonthKey;
use Carbon\CarbonImmutable;

it('parses a month key to the first day of the month', function (): void {
    $month = MonthKey::parse('2026-09');

    expect($month)->toBeInstanceOf(CarbonImmutable::class)
        ->and($month->toDateString())->toBe('2026-09-01')
        ->and($month->format('H:i:s'))->toBe('00:00:00')
        ->and(MonthKey::parse('1000-01')->toDateString())->toBe('1000-01-01')
        ->and(MonthKey::parse('9999-12')->toDateString())->toBe('9999-12-01');
});

it('formats a date as its month key', function (): void {
    expect(MonthKey::format(CarbonImmutable::parse('2026-09-17 13:00')))->toBe('2026-09')
        ->and(MonthKey::format(MonthKey::parse('2027-01')))->toBe('2027-01');
});

it('throws on a value that is not a month key', function (string $value): void {
    MonthKey::parse($value);
})->with(['', '2026', '2026-9', '2026-13', '2026-00', '0000-01', '0999-12', '2026-09-01', "2026-09\n", ' 2026-09', 'abc', '２０２６-09'])
    ->throws(InvalidArgumentException::class);
