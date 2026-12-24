<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An address nobody else signs in with. The `unique` rule compares exactly, and so misses an old account that is stored
 * with capitals.
 */
final readonly class FreeEmailAddress implements ValidationRule
{
    /**
     * @param  User|null  $except  Whose own address it may be.
     */
    public function __construct(private ?User $except = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && EmailAddress::isTaken($value, $this->except)) {
            $fail('validation.unique')->translate();
        }
    }
}
