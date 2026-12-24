<?php

declare(strict_types=1);

namespace App\Households;

/**
 * What was done to a member's account: the event in the audit trail and, for what a manager did, the kind of the notice
 * the person gets.
 */
enum MemberEvent: string
{
    case Added = 'member_added';
    case AccountChanged = 'account_changed';
    case TwoFactorRemoved = 'two_factor_removed';
    case Deactivated = 'deactivated';
    case Reactivated = 'reactivated';
    case LinkCreated = 'link_created';
    case LinkUsed = 'link_used';
}
