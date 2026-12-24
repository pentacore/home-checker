<?php

declare(strict_types=1);

namespace App\Households;

/**
 * What a manager did to a member's account: the event in the audit trail, and the kind of the notice the person gets.
 */
enum MemberEvent: string
{
    case Added = 'member_added';
    case AccountChanged = 'account_changed';
    case TwoFactorRemoved = 'two_factor_removed';
    case Deactivated = 'deactivated';
    case Reactivated = 'reactivated';
}
