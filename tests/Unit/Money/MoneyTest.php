<?php

declare(strict_types=1);

use App\Money\Currencies;
use App\Money\CurrencyMismatch;
use App\Money\Money;

it('multiplies by a decimal ratio and rounds to a whole minor unit', function (): void {
    expect(Money::of(2174600, 'SEK')->multiplyBy('0.4052287582')->minor)->toBe(881210);
});

it('rounds an exact half up, away from zero for negative amounts', function (): void {
    expect(Money::of(5, 'SEK')->multiplyBy('0.1')->minor)->toBe(1)
        ->and(Money::of(-5, 'SEK')->multiplyBy('0.1')->minor)->toBe(-1)
        ->and(Money::of(14, 'SEK')->multiplyBy('0.1')->minor)->toBe(1)
        ->and(Money::of(-14, 'SEK')->multiplyBy('0.1')->minor)->toBe(-1);
});

it('keeps the currency when multiplying', function (): void {
    expect(Money::of(1000, 'EUR')->multiplyBy('2')->currency)->toBe('EUR');
});

it('rejects a ratio that is not a decimal string', function (string $ratio): void {
    Money::of(100, 'SEK')->multiplyBy($ratio);
})->with(['', 'abc', '1e3', '1,5', ' 1'])->throws(InvalidArgumentException::class);

it('ceils to the next multiple of the step', function (): void {
    $step = Money::of(10000, 'SEK');

    expect(Money::of(881210, 'SEK')->ceilToMultipleOf($step)->minor)->toBe(890000)
        ->and(Money::of(890000, 'SEK')->ceilToMultipleOf($step)->minor)->toBe(890000)
        ->and(Money::of(890001, 'SEK')->ceilToMultipleOf($step)->minor)->toBe(900000)
        ->and(Money::of(0, 'SEK')->ceilToMultipleOf($step)->minor)->toBe(0)
        ->and(Money::of(-881210, 'SEK')->ceilToMultipleOf($step)->minor)->toBe(-880000);
});

it('refuses a step that is zero, negative or in another currency', function (): void {
    expect(fn (): Money => Money::of(100, 'SEK')->ceilToMultipleOf(Money::zero('SEK')))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): Money => Money::of(100, 'SEK')->ceilToMultipleOf(Money::of(-10, 'SEK')))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): Money => Money::of(100, 'SEK')->ceilToMultipleOf(Money::of(10, 'EUR')))
        ->toThrow(CurrencyMismatch::class);
});

it('subtracts the partner share from the month total', function (): void {
    $payer = Money::of(2179600, 'SEK')->minus(Money::of(890000, 'SEK'));

    expect($payer->minor)->toBe(1289600)
        ->and($payer->currency)->toBe('SEK');
});

it('adds, negates and compares amounts', function (): void {
    $sum = Money::of(100, 'SEK')->plus(Money::of(250, 'SEK'));

    expect($sum->minor)->toBe(350)
        ->and($sum->negate()->minor)->toBe(-350)
        ->and(Money::zero('SEK')->isZero())->toBeTrue()
        ->and($sum->isZero())->toBeFalse()
        ->and($sum->equals(Money::of(350, 'SEK')))->toBeTrue()
        ->and($sum->equals(Money::of(350, 'EUR')))->toBeFalse()
        ->and($sum->equals(Money::of(351, 'SEK')))->toBeFalse();
});

it('allocates by largest remainder so the parts sum to the whole', function (): void {
    $parts = Money::of(10001, 'SEK')->allocate(['1', '1', '1']);

    expect($parts)->toHaveCount(3)
        ->and(array_sum(array_map(fn (Money $part): int => $part->minor, $parts)))->toBe(10001)
        ->and(array_map(fn (Money $part): int => $part->minor, $parts))->toBe([3334, 3334, 3333]);
});

it('allocates by unequal decimal ratios', function (): void {
    $parts = Money::of(100, 'SEK')->allocate(['0.3', '0.7']);

    expect(array_map(fn (Money $part): int => $part->minor, $parts))->toBe([30, 70]);
});

it('allocates a negative amount symmetrically', function (): void {
    $parts = Money::of(-10001, 'SEK')->allocate(['1', '1', '1']);

    expect(array_map(fn (Money $part): int => $part->minor, $parts))->toBe([-3334, -3334, -3333]);
});

it('allocates zero into zero parts', function (): void {
    $parts = Money::of(0, 'SEK')->allocate(['1', '1']);

    expect($parts)->toHaveCount(2)
        ->and($parts[0]->isZero())->toBeTrue()
        ->and($parts[1]->isZero())->toBeTrue();
});

it('rejects ratios that cannot be allocated', function (array $ratios): void {
    Money::of(100, 'SEK')->allocate($ratios);
})->with([
    'empty' => [[]],
    'all zero' => [['0', '0']],
    'negative' => [['2', '-1']],
    'not decimal' => [['1', 'x']],
])->throws(InvalidArgumentException::class);

it('refuses to add or subtract another currency', function (): void {
    expect(fn (): Money => Money::of(100, 'SEK')->plus(Money::of(100, 'EUR')))
        ->toThrow(CurrencyMismatch::class)
        ->and(fn (): Money => Money::of(100, 'SEK')->minus(Money::of(100, 'EUR')))
        ->toThrow(CurrencyMismatch::class);
});

it('rejects a currency code that is not three uppercase letters', function (string $code): void {
    Money::of(100, $code);
})->with(['sek', 'SE', 'SEKK', 'S3K', ''])->throws(InvalidArgumentException::class);

it('reports the fraction digits of a currency', function (): void {
    expect(Currencies::fractionDigits('JPY'))->toBe(0)
        ->and(Currencies::fractionDigits('SEK'))->toBe(2)
        ->and(Currencies::fractionDigits('EUR'))->toBe(2)
        ->and(Currencies::fractionDigits('KWD'))->toBe(3);
});

it('rejects a malformed currency code for fraction digits', function (): void {
    Currencies::fractionDigits('sek');
})->throws(InvalidArgumentException::class);
