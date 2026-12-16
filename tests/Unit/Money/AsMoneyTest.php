<?php

declare(strict_types=1);

use App\Money\AsMoney;
use App\Money\Money;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

function moneyModel(array $attributes = []): Model
{
    $model = new #[Unguarded] class extends Model
    {
        use HasFactory;

        protected function casts(): array
        {
            return [
                'amount' => AsMoney::class.':amount_minor,currency',
                'fee' => AsMoney::class,
            ];
        }
    };

    return $model->forceFill($attributes);
}

it('reads a money value from explicitly named columns', function (): void {
    $model = moneyModel(['amount_minor' => 1387100, 'currency' => 'SEK']);

    expect($model->amount)->toBeInstanceOf(Money::class)
        ->and($model->amount->equals(Money::of(1387100, 'SEK')))->toBeTrue();
});

it('writes a money value to explicitly named columns', function (): void {
    $model = moneyModel();
    $model->amount = Money::of(500, 'EUR');

    expect($model->getAttributes())->toMatchArray(['amount_minor' => 500, 'currency' => 'EUR'])
        ->and($model->getAttributes())->not->toHaveKey('amount');
});

it('falls back to the minor and currency column pair of the attribute', function (): void {
    $model = moneyModel(['fee_minor' => 250, 'fee_currency' => 'SEK']);
    $model->fee = Money::of(300, 'JPY');

    expect($model->fee->equals(Money::of(300, 'JPY')))->toBeTrue()
        ->and($model->getAttributes())->toMatchArray(['fee_minor' => 300, 'fee_currency' => 'JPY']);
});

it('reads null when either column is null and clears both columns on null', function (): void {
    $model = moneyModel(['amount_minor' => null, 'currency' => 'SEK']);

    expect($model->amount)->toBeNull();

    $model->amount = Money::of(1, 'SEK');
    $model->amount = null;

    expect($model->getAttributes())->toMatchArray(['amount_minor' => null, 'currency' => null]);
});

it('refuses a value that is not a Money', function (): void {
    moneyModel()->amount = 100;
})->throws(InvalidArgumentException::class);
