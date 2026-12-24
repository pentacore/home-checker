<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * Fortify's request of the two-factor challenge, which looks the person up by the id in the session and not through the
 * user provider: someone deactivated after giving their password would still get in with the code. The challenge is
 * dropped here when the person cannot sign in any more, or has no second factor left to ask for.
 */
final class ActiveTwoFactorLoginRequest extends TwoFactorLoginRequest
{
    protected function prepareForValidation(): void
    {
        $id = $this->session()->get('login.id');

        if ($id === null) {
            return;
        }

        $user = Auth::createUserProvider('users')?->retrieveById($id);

        if (! $user instanceof User || ! $user->hasEnabledTwoFactorAuthentication()) {
            $this->session()->forget(['login.id', 'login.remember']);
        }
    }
}
