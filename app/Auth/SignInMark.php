<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * A mark of who uses the browser now: a new one with every sign-in by hand and every sign-out, and the same in between. It
 * stays when a session has run out and the remember cookie starts another for the same person. It is random, with a
 * signature by which the server alone can check whose it is, so it says nothing of the person or the session.
 *
 * A page carries it as a prop and the browser as a cookie, and by the two `resources/js/lib/signedOutPages.ts` tells the
 * pages the browser has kept of someone who has signed out since.
 */
final class SignInMark
{
    /** Read by the pages, so it is neither encrypted (bootstrap/app.php) nor closed to scripts. */
    public const string COOKIE = 'sign_in_mark';

    private const string KEY = 'sign_in_mark';

    private const int RANDOM_LENGTH = 40;

    /**
     * The mark of the session, made when it has none or has one of someone else: a sign-in keeps what is in the session of
     * the guest, and not every way out empties it.
     */
    public static function of(Request $request): string
    {
        $session = $request->session();
        $person = $request->user()?->getAuthIdentifier();
        $kept = $session->get(self::KEY);

        if (is_array($kept) && is_string($kept['mark'] ?? null) && ($kept['person'] ?? null) === $person) {
            return $kept['mark'];
        }

        // A session without any mark in which someone is signed in was started by the remember cookie: a sign-in by hand has
        // that of the guest, and a sign-out leaves the browser with another.
        $sent = $request->cookie(self::COOKIE);
        $mark = $kept === null && $person !== null && is_string($sent) && self::isFor($sent, $person)
            ? $sent
            : self::sign(Str::random(self::RANDOM_LENGTH), $person);
        $session->put(self::KEY, ['mark' => $mark, 'person' => $person]);

        return $mark;
    }

    private static function isFor(string $mark, int|string $person): bool
    {
        return hash_equals(self::sign(substr($mark, 0, self::RANDOM_LENGTH), $person), $mark);
    }

    private static function sign(string $random, int|string|null $person): string
    {
        return $random.hash_hmac('sha256', self::KEY.'|'.$random.'|'.$person, config()->string('app.key'));
    }
}
