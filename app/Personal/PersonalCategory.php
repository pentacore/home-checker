<?php

declare(strict_types=1);

namespace App\Personal;

use App\Categories\DefaultCategories;
use App\Models\User;
use App\Personal\Exceptions\PersonalChangeRefused;
use SensitiveParameter;

/**
 * Which of the household's categories something personal can have. The editors ask, so that one that was removed in the
 * meantime, or that belongs to another household, is not taken.
 */
final class PersonalCategory
{
    /**
     * @param  ?int  $current  what it has now, which it can keep though that is removed
     *
     * @throws PersonalChangeRefused when the category cannot be chosen
     */
    public static function refuseUnlessUsable(User $owner, #[SensitiveParameter] ?int $id, #[SensitiveParameter] ?int $current = null): void
    {
        if ($id === null || $id === $current) {
            return;
        }

        throw_unless($owner->householdOrFail()->categories()->whereNull('removed_at')->whereKey($id)->exists(), PersonalChangeRefused::categoryNotUsable());
    }

    /**
     * The one a debt starts with, whatever it is called; null when it is removed.
     */
    public static function ofDebts(User $owner): ?int
    {
        return $owner->household?->categories()->whereNull('removed_at')->firstWhere('key', DefaultCategories::DEBTS)?->id;
    }
}
