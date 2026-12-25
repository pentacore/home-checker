<?php

declare(strict_types=1);

namespace App\Personal;

/**
 * Whether a personal payment is money the person gets or money they pay.
 */
enum PaymentDirection: string
{
    case In = 'in';
    case Out = 'out';
}
