<?php

declare(strict_types=1);

namespace App\Utilities;

use InvalidArgumentException;

/**
 * What one month of electricity is read from: the price per kWh in öre as three parts, the kWh used, and the grid fee.
 * Prices and usage are decimal strings, never floats.
 */
final readonly class ElectricityInputs
{
    public function __construct(
        public string $spotOre,
        public string $variableOre,
        public string $markupOre,
        public string $kwh,
        public int $gridFeeMinor,
    ) {}

    /**
     * @param  array<string, mixed>  $data  The shape `toArray()` returns.
     *
     * @throws InvalidArgumentException when a key is missing or a value is not a non-negative decimal
     */
    public static function fromArray(array $data): self
    {
        return new self(
            spotOre: self::decimal($data, 'spot_ore'),
            variableOre: self::decimal($data, 'variable_ore'),
            markupOre: self::decimal($data, 'markup_ore'),
            kwh: self::decimal($data, 'kwh'),
            gridFeeMinor: self::integer($data, 'grid_fee_minor'),
        );
    }

    /**
     * @return array{spot_ore: string, variable_ore: string, markup_ore: string, kwh: string, grid_fee_minor: int}
     */
    public function toArray(): array
    {
        return [
            'spot_ore' => $this->spotOre,
            'variable_ore' => $this->variableOre,
            'markup_ore' => $this->markupOre,
            'kwh' => $this->kwh,
            'grid_fee_minor' => $this->gridFeeMinor,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function decimal(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value) || preg_match('/^\d+(?:\.\d+)?$/D', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" must be a non-negative decimal string.', $key));
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function integer(array $data, string $key): int
    {
        $value = $data[$key] ?? null;

        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException(sprintf('"%s" must be a non-negative integer.', $key));
        }

        return $value;
    }
}
