<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The id of a category of the caller's household that is not removed, or of the one the item has already, which may be. An
 * id of another household, a removed one and one that does not exist are refused in the same words. A value that is no id
 * is refused without a query, which the database would answer with an error.
 */
final readonly class UsableCategory implements ValidationRule
{
    /**
     * @param  User|null  $caller  Null only where the rules are read without a request, for the documentation.
     * @param  int|null  $current  The category the item has now; null for a new item.
     */
    public function __construct(private ?User $caller, private ?int $current) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $id = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        if ($id !== false && $id === $this->current) {
            return;
        }

        if ($id === false || $this->caller?->householdOrFail()->categories()->whereNull('removed_at')->whereKey($id)->exists() !== true) {
            $fail(__('The category does not exist or has been removed.'));
        }
    }
}
