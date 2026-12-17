<?php

declare(strict_types=1);

namespace App\Ledger;

/**
 * What an entry is for. The shares decide the balances, so the kind is for display and filtering: an expense is split
 * between parties, a debt is an IOU and a payment is money handed over to settle one.
 */
enum EntryKind: string
{
    case Expense = 'expense';
    case Debt = 'debt';
    case Payment = 'payment';
}
