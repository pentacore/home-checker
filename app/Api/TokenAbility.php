<?php

declare(strict_types=1);

namespace App\Api;

/**
 * What a personal access token may do. The abilities are not hierarchical: a token that may
 * `update` cannot `create` unless it carries `create` as well.
 */
enum TokenAbility: string
{
    case Read = 'read';
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
}
