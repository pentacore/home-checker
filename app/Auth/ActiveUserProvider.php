<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * The user provider `active-users` (config/auth.php): Eloquent's, for which a deactivated member does not exist. A
 * password, a session, a remember cookie and a password reset all look the person up here, so none of them works, and each
 * answers as for an unknown address. Passkeys, tokens and the two-factor challenge do not ask the provider and are
 * refused in `AppServiceProvider` and `ActiveTwoFactorLoginRequest`.
 */
final class ActiveUserProvider extends EloquentUserProvider
{
    /**
     * @param  Model|null  $model
     * @return Builder<Model>
     */
    #[Override]
    protected function newModelQuery($model = null)
    {
        return parent::newModelQuery($model)->whereNull('deactivated_at');
    }
}
