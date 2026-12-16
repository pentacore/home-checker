<?php

declare(strict_types=1);

namespace App\Money;

use InvalidArgumentException;
use OverflowException;

/**
 * An amount in the minor units of one currency (öre, cent). Integer arithmetic only:
 * fractional work goes through bcmath and always lands on a whole minor unit.
 */
final readonly class Money
{
    private function __construct(
        public int $minor,
        public string $currency,
    ) {}

    public static function of(int $minor, string $currency): self
    {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a three letter uppercase currency code.', $currency));
        }

        return new self($minor, $currency);
    }

    public static function zero(string $currency): self
    {
        return self::of(0, $currency);
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->toInt(bcadd((string) $this->minor, (string) $other->minor, 0)), $this->currency);
    }

    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->toInt(bcsub((string) $this->minor, (string) $other->minor, 0)), $this->currency);
    }

    public function negate(): self
    {
        return new self($this->toInt(bcmul((string) $this->minor, '-1', 0)), $this->currency);
    }

    /**
     * Multiply by a decimal string ("0.3559322034") and round half up to a whole minor
     * unit: an exact half moves away from zero, so -0.5 becomes -1 and 0.5 becomes 1.
     */
    public function multiplyBy(string $ratio): self
    {
        $scale = $this->decimalScale($ratio, signed: true);
        $product = bcmul((string) $this->minor, $ratio, $scale);
        $half = bccomp($product, '0', $scale) < 0 ? '-0.5' : '0.5';

        // bcadd with scale 0 truncates toward zero, which after adding the half is the rounding.
        return new self($this->toInt(bcadd($product, $half, 0)), $this->currency);
    }

    /**
     * The smallest multiple of $step that is not below this amount (787 693 with step 10 000 gives 790 000).
     */
    public function ceilToMultipleOf(self $step): self
    {
        $this->assertSameCurrency($step);

        throw_if($step->minor <= 0, InvalidArgumentException::class, 'The step must be a positive amount.');

        $amount = (string) $this->minor;
        $size = (string) $step->minor;
        // The remainder takes the sign of the dividend, so a negative amount is already
        // rounded toward zero, which is the ceiling.
        $remainder = bcmod($amount, $size);
        $floor = bcsub($amount, $remainder, 0);
        $ceil = bccomp($remainder, '0', 0) > 0 ? bcadd($floor, $size, 0) : $floor;

        return new self($this->toInt($ceil), $this->currency);
    }

    /**
     * Split into parts proportional to $ratios (decimal strings), largest remainder first,
     * so the parts always sum to this amount. Ties go to the earlier ratio.
     *
     * @param  list<string>  $ratios
     * @return list<self>
     */
    public function allocate(array $ratios): array
    {
        throw_if($ratios === [], InvalidArgumentException::class, 'At least one ratio is required.');

        $weights = $this->scaleToIntegers($ratios);
        $total = '0';

        foreach ($weights as $weight) {
            $total = bcadd($total, $weight, 0);
        }

        throw_if(bccomp($total, '0', 0) <= 0, InvalidArgumentException::class, 'The ratios must add up to more than zero.');

        $negative = $this->minor < 0;
        $amount = ltrim((string) $this->minor, '-');
        $shares = [];
        $remainders = [];
        $allocated = '0';

        foreach ($weights as $index => $weight) {
            $numerator = bcmul($amount, $weight, 0);
            $shares[$index] = bcdiv($numerator, $total, 0);
            $remainders[$index] = bcmod($numerator, $total);
            $allocated = bcadd($allocated, $shares[$index], 0);
        }

        $leftover = (int) bcsub($amount, $allocated, 0);

        $order = array_keys($weights);
        // usort is stable, so equal remainders keep their original order.
        usort($order, fn (int $a, int $b): int => bccomp($remainders[$b], $remainders[$a], 0));

        foreach (array_slice($order, 0, $leftover) as $index) {
            $shares[$index] = bcadd($shares[$index], '1', 0);
        }

        ksort($shares);

        $parts = [];

        foreach ($shares as $share) {
            $parts[] = new self($this->toInt($negative ? bcmul($share, '-1', 0) : $share), $this->currency);
        }

        return $parts;
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function equals(self $other): bool
    {
        return $this->minor === $other->minor && $this->currency === $other->currency;
    }

    /**
     * Turn non-negative decimal strings into integers on a shared scale ("0.3", "0.7" become 3, 7).
     *
     * @param  list<string>  $ratios
     * @return list<numeric-string>
     */
    private function scaleToIntegers(array $ratios): array
    {
        $scale = 0;

        foreach ($ratios as $ratio) {
            $scale = max($scale, $this->decimalScale($ratio, signed: false));
        }

        $factor = bcpow('10', (string) $scale, 0);
        $weights = [];

        foreach ($ratios as $ratio) {
            $this->decimalScale($ratio, signed: false);
            $weights[] = bcmul($ratio, $factor, 0);
        }

        return $weights;
    }

    /**
     * Check a decimal string and return its number of fraction digits.
     *
     * @phpstan-assert numeric-string $value
     */
    private function decimalScale(string $value, bool $signed): int
    {
        $pattern = $signed ? '/^-?\d+(?:\.(\d+))?$/' : '/^\d+(?:\.(\d+))?$/';

        if (preg_match($pattern, $value, $matches) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a %sdecimal string.', $value, $signed ? '' : 'non-negative '));
        }

        return strlen($matches[1] ?? '');
    }

    /**
     * @param  numeric-string  $value
     */
    private function toInt(string $value): int
    {
        throw_if(bccomp($value, (string) PHP_INT_MAX, 0) > 0 || bccomp($value, (string) PHP_INT_MIN, 0) < 0, OverflowException::class, 'The amount does not fit in a 64-bit integer.');

        return (int) $value;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw CurrencyMismatch::between($this->currency, $other->currency);
        }
    }
}
