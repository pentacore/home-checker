<?php

declare(strict_types=1);

namespace App\Costs\Exceptions;

use App\Costs\MonthKey;
use App\Models\User;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * A month cannot be planned because the household is not set up for it. The message names what is missing, in the
 * language of the caller, and is what the API answers with (422).
 */
final class MonthCannotBePlanned extends RuntimeException
{
    public static function noPayer(): self
    {
        return new self(__('The household has no payer. Choose who pays the bills in the household settings before planning a month.'));
    }

    public static function notTwoMembers(): self
    {
        return new self(__('The sheet can only be imported for a household of exactly two members.'));
    }

    public static function noIncome(User $member, CarbonInterface $month): self
    {
        return new self(__(':name has no income in force for :month. Add an income that starts on or before that month.', [
            'name' => $member->name,
            'month' => MonthKey::format($month),
        ]));
    }

    public static function zeroIncome(CarbonInterface $month): self
    {
        return new self(__('The incomes in force for :month add up to zero, so there is no income share to split by. Give a member an income above zero.', [
            'month' => MonthKey::format($month),
        ]));
    }
}
