<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Money\Currencies;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A currency code that is a real ISO 4217 currency. The shape (three capitals) is the `regex` rule's job and is kept next
 * to this one, so a malformed code keeps its own message; this refuses the well formed codes that name no currency, such
 * as `XYZ`, which would otherwise be stored or answered with a misleading "no exchange rate".
 */
final readonly class KnownCurrency implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Currencies::exists($value)) {
            $fail(__('Unknown currency code.'));
        }
    }
}
