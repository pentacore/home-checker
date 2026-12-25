<?php

declare(strict_types=1);

namespace App\Api;

/**
 * What a personal access token may do. The abilities are not hierarchical: a token that may
 * `update` cannot `create` unless it carries `create` as well.
 *
 * `personal` opens the owner's personal page, debts included, and what others share with them of theirs, and is needed besides one of the
 * others. No token made before it has it, so a script or an AI agent never gets at personal data unasked.
 */
enum TokenAbility: string
{
    case Read = 'read';
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    case Personal = 'personal';
}
