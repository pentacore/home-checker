<?php

declare(strict_types=1);

namespace App\Ledger\Exceptions;

use RuntimeException;
use SensitiveParameter;

/**
 * A ledger entry that cannot be recorded as asked. The message says why, in the language of the caller, and is what
 * the API answers with (422). `$aboutRate` says that it is about the rate, and `$repeatsRate` that the message has it.
 */
final class InvalidLedgerEntry extends RuntimeException
{
    private function __construct(string $message, public readonly bool $aboutRate = false, public readonly bool $repeatsRate = false)
    {
        parent::__construct($message);
    }

    public static function emptyShares(): self
    {
        return new self(__('An entry needs at least one share.'));
    }

    public static function duplicateParty(): self
    {
        return new self(__('A person can only appear once in an entry.'));
    }

    public static function invalidParty(string $key): self
    {
        return new self(__('":key" is not a member or contact.', ['key' => $key]));
    }

    public static function invalidAmount(): self
    {
        return new self(__('Every share needs an amount of zero or more.'));
    }

    public static function invalidPercentage(): self
    {
        return new self(__('Every share needs a percentage above zero.'));
    }

    public static function amountsMismatch(): self
    {
        return new self(__('The amounts of the shares must add up to the total.'));
    }

    public static function percentagesMismatch(): self
    {
        return new self(__('The percentages of the shares must add up to exactly 100.'));
    }

    public static function totalNotPositive(): self
    {
        return new self(__('The total must be more than zero.'));
    }

    public static function unknownCurrency(string $currency): self
    {
        return new self(__('":currency" is not a currency code.', ['currency' => $currency]));
    }

    public static function totalRoundsToNothing(): self
    {
        return new self(__('The total is worth less than the smallest unit of the base currency.'));
    }

    public static function totalTooLarge(string $currency): self
    {
        return new self(__('The total is too large once converted to :currency.', ['currency' => $currency]));
    }

    public static function foreignParty(): self
    {
        return new self(__('Everyone in an entry must be a member or contact of the household.'));
    }

    public static function deactivatedParty(string $name): self
    {
        return new self(__(':name is deactivated: only a payment can still name them.', ['name' => $name]));
    }

    public static function needsOneOtherHolder(): self
    {
        return new self(__('A debt or payment is between the payer and exactly one other person.'));
    }

    public static function payerOwesThemselves(): self
    {
        return new self(__('The payer cannot owe themselves.'));
    }

    public static function nobodyElseHoldsAShare(): self
    {
        return new self(__('An expense needs someone besides the payer who holds a share.'));
    }

    public static function rateForBaseCurrency(): self
    {
        return new self(__('A rate cannot be given for an amount in the base currency.'), aboutRate: true);
    }

    public static function invalidRate(#[SensitiveParameter] string $rate): self
    {
        return new self(__('":rate" is not a rate above zero.', ['rate' => $rate]), aboutRate: true, repeatsRate: true);
    }
}
