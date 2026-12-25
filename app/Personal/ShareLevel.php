<?php

declare(strict_types=1);

namespace App\Personal;

/**
 * How much of their personal data someone shares with another member. Nothing shared is no level at all.
 */
enum ShareLevel: string
{
    /** The payments the owner has picked, as they are planned (`SharedPayments`). */
    case Picked = 'picked';

    /** The whole page, as the owner sees it. */
    case All = 'all';

    /**
     * Whether this level gives what another one does.
     */
    public function includes(self $level): bool
    {
        return $this === self::All || $level === self::Picked;
    }
}
