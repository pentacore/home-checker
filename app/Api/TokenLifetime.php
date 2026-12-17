<?php

declare(strict_types=1);

namespace App\Api;

use Carbon\CarbonImmutable;

/**
 * How long a personal access token works, chosen when it is made. Sanctum refuses a token whose `expires_at` has
 * passed (401 on the API and the MCP server alike); a token made before tokens could expire has none and keeps working.
 */
enum TokenLifetime: string
{
    case ThirtyDays = '30_days';
    case NinetyDays = '90_days';
    case OneYear = '1_year';
    case Never = 'never';

    /** The lifetime the token page selects. */
    public const self DEFAULT = self::NinetyDays;

    /**
     * When a token made at `$now` stops working, or null when it never does.
     */
    public function expiresAt(CarbonImmutable $now): ?CarbonImmutable
    {
        return match ($this) {
            self::ThirtyDays => $now->addDays(30),
            self::NinetyDays => $now->addDays(90),
            self::OneYear => $now->addYear(),
            self::Never => null,
        };
    }
}
