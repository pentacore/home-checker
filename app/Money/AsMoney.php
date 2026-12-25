<?php

declare(strict_types=1);

namespace App\Money;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Pentacore\Typefinder\Attributes\TypefinderCast;

/**
 * Casts a pair of columns (a bigint of minor units and a char(3) currency) to a Money.
 *
 * Used as `AsMoney::class.':amount_minor,currency'` to name both columns, or bare as
 * `AsMoney::class`, which reads `<attribute>_minor` and `<attribute>_currency`.
 *
 * @implements CastsAttributes<Money, mixed>
 */
#[TypefinderCast('{ minor: number; currency: string }')]
final readonly class AsMoney implements CastsAttributes
{
    public function __construct(
        private ?string $minorColumn = null,
        private ?string $currencyColumn = null,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        $minor = $attributes[$this->minorColumn($key)] ?? null;
        $currency = $attributes[$this->currencyColumn($key)] ?? null;

        if ($minor === null || $currency === null) {
            return null;
        }

        return Money::of((int) $minor, (string) $currency);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, int|string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [
                $this->minorColumn($key) => null,
                $this->currencyColumn($key) => null,
            ];
        }

        if (! $value instanceof Money) {
            throw new InvalidArgumentException(sprintf('"%s" must be set to a %s or null.', $key, Money::class));
        }

        return [
            $this->minorColumn($key) => $value->minor,
            $this->currencyColumn($key) => $value->currency,
        ];
    }

    private function minorColumn(string $key): string
    {
        return $this->minorColumn ?? $key.'_minor';
    }

    private function currencyColumn(string $key): string
    {
        return $this->currencyColumn ?? $key.'_currency';
    }
}
