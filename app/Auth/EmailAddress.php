<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The address a member signs in with. The sign-in looks it up in lower case, so that is how it is stored, but an old
 * account can still have capitals in its address: two spellings of one address are the same person's.
 */
final class EmailAddress
{
    public static function normalize(string $email): string
    {
        return Str::lower(mb_trim($email));
    }

    /**
     * Whether someone has the address, in any household and however either is spelled.
     */
    public static function isTaken(string $email, ?User $except = null): bool
    {
        return User::query()
            ->whereRaw('lower(email) = ?', [self::normalize($email)])
            ->when($except, fn (Builder $query, User $user) => $query->whereKeyNot($user->id))
            ->exists();
    }
}
