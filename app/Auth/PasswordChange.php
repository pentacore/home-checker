<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Saves a password that a person chose, on the security page or with a reset link, when what allowed it still holds. That
 * was checked at the start of the request, and a one-time link (`MemberLinks`) may have set another password since.
 *
 * Every session and remember cookie of the person ends with the old password. Whoever is to stay signed in signs in again.
 */
final class PasswordChange
{
    /**
     * Locks the person's row, asks again, and saves the password, which also ends their one-time link (`User::booted`), in
     * one transaction. The household's row, which comes before this one in the order of locks, is not needed: nothing here
     * refers to it.
     *
     * @param  Closure(User): bool  $isAllowed  Asked with the person as they are now, under the lock.
     * @return bool False when it is not allowed any more; nothing is changed then.
     *
     * @param-immediately-invoked-callable $isAllowed
     */
    public static function save(User $user, #[SensitiveParameter] string $password, Closure $isAllowed): bool
    {
        return DB::transaction(function () use ($user, $password, $isAllowed): bool {
            $current = User::query()->whereKey($user->id)->lock('for no key update')->first();

            if (! $current instanceof User || ! $current->isActive() || ! $isAllowed($current)) {
                return false;
            }

            $user->setRememberToken(Str::random(60));

            // The revocation is an instant to the microsecond, read after the person's row was locked: see SignInStamp.
            return $user->forceFill(['password' => $password, 'sessions_revoked_at' => CarbonImmutable::now('UTC')])->save();
        });
    }
}
