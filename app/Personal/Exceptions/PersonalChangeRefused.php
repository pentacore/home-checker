<?php

declare(strict_types=1);

namespace App\Personal\Exceptions;

use RuntimeException;

/**
 * Something personal cannot be changed as asked. Nothing was changed. The message is in the language of the caller, and the
 * API answers with it as a 422. It never tells a payment's name, comment or amount.
 */
final class PersonalChangeRefused extends RuntimeException
{
    /**
     * A payment starts with its first price, so that one stays whether or not others follow.
     */
    public static function onlyPrice(): self
    {
        return new self(__('The first price of a payment cannot be removed. Change it, or delete the payment.'));
    }

    /**
     * Nothing is due after a payment made once.
     */
    public static function onceHasNoLaterPrice(): self
    {
        return new self(__('A payment made once cannot have a later price.'));
    }

    /**
     * What is paid once counts in its month alone, and a closed month keeps its figures.
     */
    public static function onceInClosedMonth(): self
    {
        return new self(__('The payment is in a closed month. Reopen the month to change the amount.'));
    }

    /**
     * Money in is only seen by those the whole page is shared with.
     */
    public static function incomeIsNotShared(): self
    {
        return new self(__('Only payments can be shown to others, not money in.'));
    }

    /**
     * A price starts from the first month up to the last, and the last month is not before the first.
     */
    public static function outsidePayment(): self
    {
        return new self(__('The month is outside the payment: it must be from its first month up to its last.'));
    }

    /**
     * A line in a closed month, or one with something typed on it, is what the person keeps.
     */
    public static function inUse(): self
    {
        return new self(__('The payment has been used in a month. Give it a last month instead.'));
    }

    /**
     * A month to come is calculated, and there is nothing before the first month.
     */
    public static function monthNotOpenable(): self
    {
        return new self(__('Only the current month can be opened, or one you have missed since the first you opened.'));
    }

    /**
     * A closed month never lacks the part of the household. The reason is not told.
     */
    public static function householdNotReady(): self
    {
        return new self(__("The month cannot be closed: the household's part of it is not known yet."));
    }

    /**
     * An amount in another currency cannot be converted, one due that month or one spread over it.
     */
    public static function rateUnavailable(): self
    {
        return new self(__('The month cannot be closed: an exchange rate is not available right now. Try again later.'));
    }

    /**
     * Asked once: the household's month is stored and still open.
     */
    public static function householdMonthOpen(): self
    {
        return new self(__("The household's month is still open, so your part of it can change. Confirm to close anyway."));
    }

    /**
     * Asked once: the household has not stored the month, so its part is only calculated.
     */
    public static function householdMonthNotOpened(): self
    {
        return new self(__('The household has not opened the month, so your part of it is calculated and can change. Confirm to close anyway.'));
    }

    /**
     * What was really paid is given as it was agreed or as the bank statement has it.
     */
    public static function wrongCurrency(): self
    {
        return new self(__('Enter the amount in the currency of the line or of the household.'));
    }

    /**
     * It would come back as soon as the payment changes.
     */
    public static function lineOfPayment(): self
    {
        return new self(__('The line belongs to a payment and cannot be removed. Give the payment a last month, or enter what was really paid.'));
    }

    /**
     * One's own page is always seen.
     */
    public static function sharedWithYourself(): self
    {
        return new self(__('You cannot share with yourself.'));
    }

    /**
     * Sharing ends with a deactivation, and does not start before the member is back.
     */
    public static function recipientDeactivated(): self
    {
        return new self(__('The member is deactivated, so nothing can be shared with them.'));
    }
}
