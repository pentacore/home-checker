<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * When a session was signed in, to tell the sessions from before a revocation (`users.sessions_revoked_at`) from those
 * after it: sessions live in Redis, where they cannot be found by user.
 *
 * Both times are microseconds of one clock, and both are read while the user's row is locked, so the two can be put in
 * order even within the same second: a sign-in that gets the row first is before the revocation, and one that has to wait
 * for it finds the member deactivated and gets no stamp. A tie counts as before, since signing in again costs little.
 */
final class SignInStamp
{
    private const string KEY = 'signed_in_at';

    /**
     * Listens to every sign-in: password, passkey, two-factor challenge and remember cookie.
     */
    public function handle(Login $event): void
    {
        if (! $event->user instanceof User || ! request()->hasSession()) {
            return;
        }

        $id = $event->user->id;
        $stamp = DB::transaction(function () use ($id): ?int {
            $user = User::query()->whereKey($id)->sharedLock()->first();

            return $user instanceof User && $user->isActive() ? self::microseconds(CarbonImmutable::now('UTC')) : null;
        });

        if ($stamp === null) {
            request()->session()->forget(self::KEY);
        } else {
            request()->session()->put(self::KEY, $stamp);
        }
    }

    /**
     * Whether the session was signed in before the user's sessions were last revoked. One without a stamp was, unless they
     * never have been: the sessions from before there were stamps go on.
     */
    public static function isRevoked(Session $session, User $user): bool
    {
        if (! $user->sessions_revoked_at instanceof CarbonInterface) {
            return false;
        }

        $stamp = $session->get(self::KEY);

        return ! is_int($stamp) || $stamp <= self::microseconds($user->sessions_revoked_at);
    }

    private static function microseconds(CarbonInterface $moment): int
    {
        return (int) $moment->format('Uu');
    }
}
