<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The password reset links that were sent and not used. Laravel keeps them by address and not by person, so one for an
 * address that changes hands would open the account of whoever has it next. `User` forgets those of an address that is
 * given up or taken, whatever code saves the change.
 */
final class PasswordResetLinks
{
    /**
     * Ends every link sent to the addresses, however they are spelled.
     */
    public static function forget(?string ...$addresses): void
    {
        $addresses = array_map(fn (string $address): string => Str::lower(mb_trim($address)), array_filter($addresses, is_string(...)));

        DB::table(config()->string('auth.passwords.users.table'))->whereIn(DB::raw('lower(email)'), $addresses)->delete();
    }
}
