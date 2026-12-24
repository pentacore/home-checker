<?php

declare(strict_types=1);

namespace App\Households\Exceptions;

use App\Costs\MonthKey;
use App\Models\User;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * What a member contributes, or who pays the bills, cannot be changed as asked. Nothing was changed. The message is in
 * the language of the caller and is what the API answers with, with `$status`. `$errors` are the fields it names, if any.
 */
final class ContributionRefused extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(string $message, public readonly int $status, public readonly array $errors = [])
    {
        parent::__construct($message);
    }

    /**
     * The change would reach into a closed month.
     */
    public static function closedMonth(): self
    {
        return new self(__('A contribution can only change from a month after the latest closed one. Reopen the closed month first, or choose a later month.'), 409);
    }

    /**
     * The change would take out, or change the terms of, someone whose transfer has been received.
     */
    public static function transferReceived(User $member, CarbonInterface $month): self
    {
        return new self(__('The transfer of :name for :month is marked as received. Remove the mark before changing the contribution.', [
            'name' => $member->name,
            'month' => MonthKey::format($month),
        ]), 409);
    }

    /**
     * The change would give someone else, on a share, another amount than the one that has been received.
     */
    public static function receivedAmountChanges(User $member, CarbonInterface $month): self
    {
        return new self(__('The transfer of :name for :month is marked as received, and this change would give it another amount. Remove the mark first, or let the change start after that month.', [
            'name' => $member->name,
            'month' => MonthKey::format($month),
        ]), 409);
    }

    /**
     * Costs cannot be shared by income between people of whom one has none.
     */
    public static function noIncome(User $member, CarbonInterface $month): self
    {
        $message = __(':name has no income in force for :month. Add an income that starts on or before that month.', [
            'name' => $member->name,
            'month' => MonthKey::format($month),
        ]);

        return new self($message, 422, ['income' => [$message]]);
    }

    /**
     * A deactivated member contributes nothing until they are reactivated.
     */
    public static function deactivated(User $member): self
    {
        return new self(__(':name is deactivated and cannot contribute. Reactivate the member first.', ['name' => $member->name]), 422);
    }
}
