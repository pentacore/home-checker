<?php

declare(strict_types=1);

namespace App\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Whether a cost is paid the month after it is used can only be said yes to for a utility: no other cost has a use.
 * Whether the value is a boolean is the `boolean` rule's job.
 */
final readonly class OnlyForUtility implements ValidationRule
{
    public function __construct(private bool $isUtility) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->isUtility && filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            $fail(__('Only a utility can be paid the month after it is used.'));
        }
    }
}
