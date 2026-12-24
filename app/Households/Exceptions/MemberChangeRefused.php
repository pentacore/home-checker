<?php

declare(strict_types=1);

namespace App\Households\Exceptions;

use RuntimeException;

/**
 * A member's account cannot be changed as asked. Nothing was changed. The message is in the language of the caller.
 */
final class MemberChangeRefused extends RuntimeException
{
    /**
     * Someone else has to do it, so that nobody shuts themselves out.
     */
    public static function yourself(): self
    {
        return new self(__('You cannot do this to your own account. Ask another manager.'));
    }

    /**
     * The payer is always an active manager.
     */
    public static function payer(): self
    {
        return new self(__('The member who pays the bills must stay an active manager. Choose another payer first.'));
    }

    /**
     * There is always at least one active manager.
     */
    public static function lastManager(): self
    {
        return new self(__('The household needs at least one active manager. Make someone else a manager first.'));
    }

    /**
     * A password would not let them in.
     */
    public static function deactivated(): self
    {
        return new self(__('The member is deactivated. Reactivate them first.'));
    }

    /**
     * What a member contributed to a closed month stays.
     */
    public static function lastMonthClosed(): self
    {
        return new self(__('The last contributing month cannot be before the latest closed month.'));
    }
}
