<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Auth\PasswordChange;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use Illuminate\Auth\Recaller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $request->user()
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey): array => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/Security', $props);
    }

    /**
     * Update the user's password, and sign them out everywhere but here.
     *
     * @throws ValidationException when the current password is not the one that was given any more
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        // The hash that the current password was checked against.
        $checked = $user->password;
        $remembered = $this->isRemembered($request, $user);

        if (! PasswordChange::save($user, $request->string('password')->value(), fn (User $current): bool => $current->password === $checked)) {
            throw ValidationException::withMessages(['current_password' => __('validation.current_password')]);
        }

        // The change ended every session. This browser signs in again: a new session id and CSRF token, the hash of the new
        // password that Sanctum compares, the stamp of SignInStamp and, if it had a remember cookie, a new one.
        Auth::guard('web')->login($user, $remembered);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated.')]);

        return back();
    }

    /**
     * Whether this browser has a remember cookie of the user that works, and not one that has ended or is someone else's.
     */
    private function isRemembered(Request $request, User $user): bool
    {
        $cookie = $request->cookie(Auth::guard('web')->getRecallerName());

        if (! is_string($cookie)) {
            return false;
        }

        $recaller = new Recaller($cookie);

        return $recaller->valid()
            && $recaller->id() === (string) $user->id
            && hash_equals((string) $user->getRememberToken(), $recaller->token());
    }
}
