<?php

declare(strict_types=1);

namespace App\Households;

use App\Models\User;
use Carbon\CarbonInterface;
use RuntimeException;

final class IncomeShareUnavailable extends RuntimeException
{
    /**
     * @param  User|null  $member  The member who has no income in force; null when the reason is not one member's.
     */
    public function __construct(string $message, public readonly ?User $member = null)
    {
        parent::__construct($message);
    }

    public static function noIncome(User $member, CarbonInterface $month): self
    {
        return new self(sprintf(
            '%s (user %d) has no income in force for %s.',
            $member->name,
            $member->id,
            $month->format('Y-m'),
        ), $member);
    }

    public static function zeroTotal(CarbonInterface $month): self
    {
        return new self(sprintf('The incomes in force for %s add up to zero, so there is no share to compute.', $month->format('Y-m')));
    }
}
