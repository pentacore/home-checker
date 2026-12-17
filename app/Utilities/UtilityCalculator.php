<?php

declare(strict_types=1);

namespace App\Utilities;

use App\Money\Money;
use InvalidArgumentException;

/**
 * Turns a month's utility inputs into the total of the month. Decimal work is bcmath at scale 12, with one rounding
 * step per rule, half up.
 *
 * A saved reading keeps the total computed at save time, so changing a rule here never rewrites history.
 */
final class UtilityCalculator
{
    private const int SCALE = 12;

    /**
     * Electricity: the price per kWh in öre (spot, variable and markup added) divided by 100, times the kWh, plus 25 % VAT, is the
     * retail part in kronor, rounded half up to a whole krona; the grid fee is added in minor units.
     *
     * Metered supply: the unit price times the quantity, rounded half up to a whole minor unit.
     *
     * @throws InvalidArgumentException when the inputs are not those of the kind
     */
    public static function total(UtilityKind $kind, ElectricityInputs|MeteredInputs $inputs, string $currency): Money
    {
        if ($kind === UtilityKind::Electricity && $inputs instanceof ElectricityInputs) {
            return self::electricity($inputs, $currency);
        }

        if ($kind === UtilityKind::Metered && $inputs instanceof MeteredInputs) {
            return Money::of($inputs->unitPriceMinor, $currency)->multiplyBy($inputs->quantity);
        }

        throw new InvalidArgumentException(sprintf('%s inputs do not belong to a %s utility.', $inputs::class, $kind->value));
    }

    private static function electricity(ElectricityInputs $inputs, string $currency): Money
    {
        $oerePerKwh = bcadd(bcadd(self::decimal($inputs->spotOre), self::decimal($inputs->variableOre), self::SCALE), self::decimal($inputs->markupOre), self::SCALE);
        $kronor = bcdiv(bcmul(bcmul($oerePerKwh, self::decimal($inputs->kwh), self::SCALE), '1.25', self::SCALE), '100', self::SCALE);

        // Everything is non-negative, so adding a half and cutting the fraction rounds half up.
        $wholeKronor = bcadd($kronor, '0.5', 0);
        $retailMinor = (int) bcmul($wholeKronor, '100', 0);

        return Money::of($retailMinor, $currency)->plus(Money::of($inputs->gridFeeMinor, $currency));
    }

    /**
     * @return numeric-string
     *
     * @throws InvalidArgumentException when the value is not a non-negative decimal string
     */
    private static function decimal(string $value): string
    {
        throw_if(! is_numeric($value) || preg_match('/^\d+(?:\.\d+)?$/D', $value) !== 1, InvalidArgumentException::class, sprintf('"%s" is not a non-negative decimal string.', $value));

        return $value;
    }
}
