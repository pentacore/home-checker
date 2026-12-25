<?php

declare(strict_types=1);

namespace App\Personal;

/**
 * Where the pay of a personal month comes from: the person's own pay after tax, the income the household splits by, which
 * may be before tax, or nowhere.
 */
enum PaySource: string
{
    case Own = 'own';
    case Household = 'household';
    case None = 'none';
}
