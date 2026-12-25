<?php

declare(strict_types=1);

namespace App\Personal;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The lock every personal change starts with: the owner's row in `users`. Call inside a transaction; it lasts until that
 * ends. Rows that only refer to the owner can still be added elsewhere, so the household does not wait for it.
 */
final class OwnerLock
{
    /**
     * The owner as they are now, their row locked.
     *
     * @param  Builder<User>  $owner
     *
     * @throws ModelNotFoundException when there is no such person, or what they are looked up by is gone
     */
    public static function acquire(Builder $owner): User
    {
        return $owner->lock('for no key update')->firstOrFail();
    }
}
