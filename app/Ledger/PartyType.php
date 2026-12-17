<?php

declare(strict_types=1);

namespace App\Ledger;

/**
 * What a ledger party is: a member of the household (a user) or a contact, a person without a login.
 */
enum PartyType: string
{
    case Member = 'member';
    case Contact = 'contact';
}
