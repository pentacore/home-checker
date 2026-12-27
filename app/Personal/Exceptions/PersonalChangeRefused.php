<?php

declare(strict_types=1);

namespace App\Personal\Exceptions;

use App\Ledger\Exceptions\InvalidLedgerEntry;
use RuntimeException;
use SensitiveParameter;

/**
 * Something personal cannot be changed as asked. Nothing was changed. The message is in the language of the caller, and the
 * API answers with it as a 422. It never tells the name, comment or amount of a payment, a debt or an expense. `$field` is the field of the
 * request it is about, when it is one.
 */
final class PersonalChangeRefused extends RuntimeException
{
    private function __construct(string $message, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }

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
     * Asked once: an expense of the month has a day ahead. The other thing to confirm, if there is one, is told with it, as one
     * answer confirms both.
     */
    public static function expenseToCome(?self $other = null): self
    {
        return new self($other instanceof self
            ? __('An expense still to come counts as paid.').' '.$other->getMessage()
            : __('An expense still to come counts as paid. Confirm to close anyway.'));
    }

    /**
     * What was really paid is given as it was agreed or as the bank statement has it. On a debt it also changes what is left,
     * so there it is only in the currency of the debt.
     */
    public static function wrongCurrency(bool $ofDebt = false): self
    {
        return new self($ofDebt
            ? __('Enter the amount in the currency of the debt.')
            : __('Enter the amount in the currency of the line or of the household.'));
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

    /**
     * The answer about the expenses belongs to a whole page that is shared.
     */
    public static function wholePageNotShared(): self
    {
        return new self(__('You do not share the whole page with the member any longer, so nothing was changed.'), 'includes_expenses');
    }

    /**
     * Enough for a person, and few enough to project them all for one page.
     */
    public static function tooManyDebts(): self
    {
        return new self(__('You can have at most 50 debts. Delete one you no longer need first.'));
    }

    /**
     * Enough for one payment, and few enough to divide it among them for one page.
     */
    public static function tooManyLoans(): self
    {
        return new self(__('A debt can have at most 20 loans.'));
    }

    /**
     * More than can be counted, so that there would be no forecast. The loans that are not changed count too. How much it is, is
     * not told.
     */
    public static function loansTooLarge(): self
    {
        return new self(__('The loans are too large together. Check what is owed on each of them.'));
    }

    /**
     * Nothing would ever be paid on a loan without one. Which loan it is is not told, only that it may not be the one that was
     * changed: they share one payment.
     */
    public static function loanNeedsMinimum(): self
    {
        return new self(__('A loan would still owe something when the debt is paid by the minimums, but has no minimum then. It can be another loan than the one you change. Enter a minimum above 0 for it.'));
    }

    /**
     * Any other debt has a balance and a rate of its own.
     */
    public static function notCollected(): self
    {
        return new self(__('Loans can only be entered on a debt that is made of loans.'));
    }

    /**
     * What is owed on collected loans is the sum of them.
     */
    public static function collectedHasLoans(): self
    {
        return new self(__('This debt is made of loans. Enter balances and rates on each loan.'));
    }

    /**
     * What was paid was divided among the loans there were, and a closed month keeps its figures.
     */
    public static function loanIsPaid(): self
    {
        return new self(__('Payments have been made on the loan, so it cannot be deleted. If it is paid off, enter 0 as its balance.'));
    }

    /**
     * A collected debt is projected from its loans, so it always has one.
     */
    public static function onlyLoan(): self
    {
        return new self(__('It is the only loan of the debt. Delete the debt instead.'));
    }

    /**
     * What is entered, paid or bought on it from the month on would be counted beside the loans that take its place. Which debt
     * it is, and which of these it was, is not told.
     */
    public static function debtCannotMove(): self
    {
        return new self(__('A debt cannot be moved if it is in another currency, is made of loans itself or has already been moved. From the month of the move it must have no line that is closed or paid, no balance and no purchase marked with it.'));
    }

    /**
     * What a debt owed goes on in a loan, and a loan that came with a move was a debt before.
     */
    public static function moveNeedsLoan(): self
    {
        return new self(__('Choose both the debts that move here and which of the loans came from them.'));
    }

    /**
     * What was paid on the loans was not paid on the debts that would come back.
     */
    public static function moveIsPaid(): self
    {
        return new self(__('The debt has a line that is closed or already paid in the month of the move or later, so the move cannot be undone. Take away the actual amount or reopen the month first.'));
    }

    /**
     * From then on it is part of another debt. On a line of a month it is about the actual amount.
     */
    public static function debtIsMoved(bool $isOnLine = false): self
    {
        return new self(__('The debt has been moved to another one, so it cannot be changed from the month of the move. Undo the move first, or choose an earlier month.'), $isOnLine ? 'actual_minor' : null);
    }

    /**
     * The debts that moved would be left without a loan.
     */
    public static function loanCameWithMove(): self
    {
        return new self(__('It is the last loan that came from a debt that was moved here. Undo the move instead.'));
    }

    /**
     * Of loans that are collected some may be new and others not.
     */
    public static function collectedIsNotNew(): self
    {
        return new self(__('This debt is made of loans. Say for each loan whether it is new.'), 'is_new');
    }

    /**
     * It was a debt before, which the history already has.
     *
     * @param  int|null  $place  that of the loan among those entered together; null for one by itself
     */
    public static function loanCameWithMoveIsNotNew(?int $place = null): self
    {
        return new self(__('The loan was part of a debt that was moved here, so it cannot be new.'), $place === null ? 'is_new' : "loans.{$place}.is_new");
    }

    /**
     * What is new was not owed before. Said both when older balances are entered and when a debt or a loan that has them is
     * marked as new.
     */
    public static function newDebtHasOlder(bool $isMarked = false): self
    {
        return new self($isMarked
            ? __('Older balances are entered, so it cannot be a new debt. Remove them first.')
            : __('The debt is marked as new, so it has no older balances. Change that first.'), $isMarked ? 'is_new' : 'balances');
    }

    /**
     * From its first month the debt has balances that count.
     *
     * @param  int  $place  that of the balance among those entered together
     */
    public static function olderNotBefore(int $place): self
    {
        return new self(__('An older balance must be from a month before the first month of the debt.'), "balances.{$place}.month");
    }

    /**
     * Enough for a history, and few enough to show it all.
     *
     * @param  int  $place  that of the balance among those entered together
     */
    public static function olderTooFarBack(int $place): self
    {
        return new self(__('An older balance can be from at most 10 years back.'), "balances.{$place}.month");
    }

    /**
     * What was owed before is entered on the debts that moved, and would be counted twice here. A loan that was added later was
     * not there before either.
     */
    public static function nothingOlderHere(): self
    {
        return new self(__('This debt has no loan of its own from its first month, so it takes no older balances. What was owed on a debt that was moved here is entered on that debt.'), 'balances');
    }

    /**
     * They would be left without a loan, and be counted beside those of a debt that moved here.
     */
    public static function loanHasOlder(): self
    {
        return new self(__('The older balances of the debt are what was owed on this loan. Remove them before you delete the loan.'));
    }

    /**
     * A bill tells what was bought on a card, and a first balance is all new or all old. Which it was is not told.
     *
     * @param  int|null  $place  that of the balance among those entered together; null for one by itself
     */
    public static function borrowedNotHere(?int $place = null): self
    {
        return new self(__('New borrowing cannot be entered on a card, with the first balance or as more than the balance.'), $place === null ? 'borrowed_minor' : "balances.{$place}.borrowed_minor");
    }

    /**
     * The kind of a debt decides how it can be paid, how often, and whether purchases are added to it.
     */
    public static function wayDoesNotFit(): self
    {
        return new self(__('This way of paying is not for this kind of debt.'));
    }

    /**
     * What was due earlier belongs to the plan before.
     */
    public static function dueBeforeStart(): self
    {
        return new self(__('The first payment cannot be due before the month the change applies from.'));
    }

    /**
     * Whoever sees a card paid in full sees what was owed on it.
     */
    public static function cardIsNotShared(): self
    {
        return new self(__('A card cannot be shown to others: what is paid often tells what is owed.'));
    }

    /**
     * A debt is projected from its first balance, so nothing applies before it.
     */
    public static function beforeDebt(bool $isCard, string $field): self
    {
        return new self($isCard
            ? __('The card is entered from a later month. Choose its first month or a later one.')
            : __('The debt is entered from a later month. Choose its first month or a later one.'), $field);
    }

    /**
     * A card gets no bill from the month it is ended.
     */
    public static function cardHasEnded(): self
    {
        return new self(__('The card is ended by then. Choose an earlier month, or take the card up again first.'), 'month');
    }

    /**
     * A debt is projected from its first month, and a card up to the month it is ended. On a line of a month it is about the
     * actual amount.
     */
    public static function outsideDebt(bool $isOnLine = false): self
    {
        return new self(__('The month is outside the debt. Nothing can be entered before its first month, and a card ends after its last balance.'), $isOnLine ? 'actual_minor' : null);
    }

    /**
     * Nothing is paid on a line that is left for its comment once the debt is paid off.
     */
    public static function paidOffByThen(): self
    {
        return new self(__('The debt is already paid off this month, so no amount can be entered. If something is owed after all, enter it as a new balance.'), 'actual_minor');
    }

    /**
     * A debt is projected from a balance, a rate and a plan, so it always has one of each from its start.
     */
    public static function onlyEntry(): self
    {
        return new self(__('The debt needs this one, so it cannot be removed. Change it, or delete the debt.'));
    }

    /**
     * A card that is ended has no more payments, so what is owed would never be paid.
     */
    public static function cardHasDebt(): self
    {
        return new self(__('The card can only be ended from a month when nothing is owed on it.'));
    }

    /**
     * The same of a card that is ended already, when its balance, rate or plan would change.
     */
    public static function endedCardWouldOwe(): self
    {
        return new self(__('The card is ended, and something would still be owed on it. Take the card up again first.'));
    }

    /**
     * A debt that is not a card ends by itself.
     */
    public static function onlyCardsEnd(): self
    {
        return new self(__('Only a card can be ended. Other debts are done when they are paid off.'));
    }

    /**
     * A closed month keeps its figures, and what was paid went by the rate and plan of its month.
     */
    public static function monthIsSettled(): self
    {
        return new self(__('The debt has a line that month which is closed or already paid. Choose a later month, or reopen the month.'));
    }

    /**
     * The payment would be counted beside the debt, or a closed month would change.
     */
    public static function paymentCannotBeReplaced(): self
    {
        return new self(__('The payment cannot be replaced by this debt. It must be money out in the same currency, and from the first payment of the debt it must not be in a closed month or have an amount in another currency.'));
    }

    /**
     * What is paid beside the plan is a higher actual amount in a month that has a line.
     */
    public static function debtHasLine(): self
    {
        return new self(__('The debt already has a line that month. Enter what was really paid on it.'));
    }

    /**
     * A line in a closed month, or one with something typed on it, is what the person keeps.
     */
    public static function debtInUse(): self
    {
        return new self(__('The debt has been used in a month, so it cannot be deleted.'));
    }

    /**
     * It would come back as soon as the debt changes.
     */
    public static function lineOfDebt(): self
    {
        return new self(__('The line belongs to a debt and cannot be removed. Enter what was really paid, or change the debt.'));
    }

    /**
     * One that is removed, of another household or not there at all: the same words, as in `UsableCategory`.
     */
    public static function categoryNotUsable(): self
    {
        return new self(__('The category does not exist or has been removed.'), 'category_id');
    }

    /**
     * It would say something else than the payment or debt it is the line of.
     */
    public static function categoryOfLine(): self
    {
        return new self(__('The line belongs to a payment or a debt. Choose the category there.'), 'category_id');
    }

    /**
     * An expense always counts something, so it is not stored without a rate.
     */
    public static function expenseRateUnavailable(): self
    {
        return new self(__('No exchange rate can be had right now. Enter a rate yourself, or try again later.'), 'rate');
    }

    /**
     * The rate itself is not repeated.
     */
    public static function rateNotUsable(): self
    {
        return new self(__('The rate must be a number above zero.'), 'rate');
    }

    /**
     * As for an entry of the ledger.
     */
    public static function rateForBaseCurrency(): self
    {
        return new self(__('A rate cannot be given for an amount in the base currency.'), 'rate');
    }

    /**
     * It would count nothing.
     */
    public static function expenseTooSmall(): self
    {
        return new self(__("The amount comes to nothing in the household's currency."), 'total_minor');
    }

    /**
     * More than is kept, as for an entry of the ledger.
     */
    public static function expenseTooLarge(): self
    {
        return new self(__("The amount is too large in the household's currency."), 'total_minor');
    }

    /**
     * Enough for a person, and few enough to show them all.
     */
    public static function tooManyExpenses(): self
    {
        return new self(__('You can have at most 1,000 expenses in a month.'), 'spent_on');
    }

    /**
     * A purchase on a card leaves the account with its bill, so there must be one.
     */
    public static function cardNotInUse(): self
    {
        return new self(__('The card is not in use that month. Choose another card, or none.'), 'debt_id');
    }

    /**
     * The purchases would count as paid at once. Which they are is not told.
     */
    public static function cardHasPurchases(): self
    {
        return new self(__('Purchases are marked with the card, so it cannot be deleted. End it instead.'));
    }

    /**
     * A purchase needs a bill to come. Which it is is not told.
     */
    public static function cardEndsBeforePurchase(): self
    {
        return new self(__('The card cannot be ended from that month: a purchase is marked with it then or later.'));
    }

    /**
     * What someone else paid was never an expense of the owner.
     */
    public static function onlyOwnExpensesAreShared(): self
    {
        return new self(__('Only an expense you paid yourself can be made shared.'));
    }

    /**
     * What an expense would become is not valid, in the words of the ledger. The expense is still private, so this is not logged
     * as the ledger's own refusals are, and a rate is not repeated.
     */
    public static function entryNotValid(#[SensitiveParameter] InvalidLedgerEntry $reason): self
    {
        return $reason->repeatsRate ? self::rateNotUsable() : new self($reason->getMessage(), $reason->aboutRate ? 'rate' : null);
    }
}
