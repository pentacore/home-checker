<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

/**
 * When a session was signed in, to tell the sessions from before a revocation (`users.sessions_revoked_at`) from those
 * after it: sessions live in Redis, where they cannot be found by user.
 *
 * Both times are microseconds of one clock, and both are read while the user's row is locked, so the two can be put in
 * order even within the same second: a sign-in that gets the row first is before the revocation, and one that has to wait
 * for it finds the member deactivated, or with another password than the one it checked, and gets no stamp. A tie counts as
 * before, since signing in again costs little.
 */
final class SignInStamp
{
    private const string SIGNED_IN = 'signed_in_at';

    /** Beside Fortify's `login.id` and `login.remember`. */
    private const string CHALLENGED = 'login.started_at';

    /**
     * Listens to every sign-in (password, passkey, two-factor challenge and remember cookie), and to the start of a
     * two-factor challenge, which is a sign-in under way.
     */
    public function handle(Login|TwoFactorAuthenticationChallenged $event): void
    {
        if (! $event->user instanceof User || ! request()->hasSession()) {
            return;
        }

        $signingIn = $event->user;
        $stamp = DB::transaction(function () use ($signingIn): ?int {
            $user = User::query()->whereKey($signingIn->id)->sharedLock()->first();

            // Of this password: one that was changed since it was checked is not what the person signed in with. The remember
            // cookie of such a sign-in is worth nothing either, since it is checked against the password too.
            return $user instanceof User && $user->isActive() && $user->password === $signingIn->password
                ? self::microseconds(CarbonImmutable::now('UTC'))
                : null;
        });
        $key = $event instanceof Login ? self::SIGNED_IN : self::CHALLENGED;

        if ($stamp === null) {
            request()->session()->forget($key);
        } else {
            request()->session()->put($key, $stamp);
        }
    }

    /**
     * Whether the session was signed in before the user's sessions were last revoked. One without a stamp was, unless they
     * never have been: the sessions from before there were stamps go on.
     */
    public static function isRevoked(Session $session, User $user): bool
    {
        return self::isBeforeRevocation($session->get(self::SIGNED_IN), $user);
    }

    /**
     * The same for the two-factor challenge in the session: whether its password was given before the revocation.
     */
    public static function isChallengeRevoked(Session $session, User $user): bool
    {
        return self::isBeforeRevocation($session->get(self::CHALLENGED), $user);
    }

    private static function isBeforeRevocation(mixed $stamp, User $user): bool
    {
        if (! $user->sessions_revoked_at instanceof CarbonInterface) {
            return false;
        }

        return ! is_int($stamp) || $stamp <= self::microseconds($user->sessions_revoked_at);
    }

    private static function microseconds(CarbonInterface $moment): int
    {
        return (int) $moment->format('Uu');
    }
}
