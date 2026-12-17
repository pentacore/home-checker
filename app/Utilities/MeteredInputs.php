<?php

declare(strict_types=1);

namespace App\Utilities;

use InvalidArgumentException;

/**
 * What one month of a metered supply such as water is read from: the price of one unit in minor units and the
 * quantity used, a decimal string.
 */
final readonly class MeteredInputs
{
    public function __construct(
        public int $unitPriceMinor,
        public string $quantity,
    ) {}

    /**
     * @param  array<string, mixed>  $data  The shape `toArray()` returns.
     *
     * @throws InvalidArgumentException when a key is missing or a value is not a non-negative number
     */
    public static function fromArray(array $data): self
    {
        $price = $data['unit_price_minor'] ?? null;
        $quantity = $data['quantity'] ?? null;

        throw_if(! is_int($price) || $price < 0, InvalidArgumentException::class, '"unit_price_minor" must be a non-negative integer.');

        throw_if(! is_string($quantity) || preg_match('/^\d+(?:\.\d+)?$/D', $quantity) !== 1, InvalidArgumentException::class, '"quantity" must be a non-negative decimal string.');

        return new self($price, $quantity);
    }

    /**
     * @return array{unit_price_minor: int, quantity: string}
     */
    public function toArray(): array
    {
        return [
            'unit_price_minor' => $this->unitPriceMinor,
            'quantity' => $this->quantity,
        ];
    }
}
