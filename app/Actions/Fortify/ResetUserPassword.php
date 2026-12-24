<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Auth\PasswordChange;
use App\Auth\PasswordResetLinks;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password. The broker has checked the token before.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException when the password is not good enough, or the reset link was ended meanwhile
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $saved = PasswordChange::save($user, $input['password'], function (User $current) use ($input): bool {
            if (! Password::broker(config()->string('fortify.passwords'))->tokenExists($current, $input['token'])) {
                return false;
            }

            PasswordResetLinks::forget($current->email);

            return true;
        });

        if (! $saved) {
            throw ValidationException::withMessages(['email' => __(Password::INVALID_TOKEN)]);
        }
    }
}
