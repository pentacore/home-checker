<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Costs\LineConverter;
use App\Costs\MonthKey;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Personal\PersonalLimits;
use App\Personal\PersonalMonths;
use Closure;

/**
 * What the requests about the personal page share: the limits that `PaymentEditor`, `DebtEditor` and `PersonalMonthEditor`
 * hold to, with a text for each. None of the texts repeats the value.
 */
final class PersonalRules
{
    /**
     * @return list<string>
     */
    public static function name(): array
    {
        return ['string', 'max:'.PersonalLimits::NAME_LENGTH];
    }

    /**
     * A payment's comment or a line's note.
     *
     * @return list<string>
     */
    public static function comment(): array
    {
        return ['nullable', 'string', 'max:'.PersonalLimits::COMMENT_LENGTH];
    }

    /**
     * An amount in minor units.
     *
     * @return list<string|Closure(string, mixed, Closure(string): mixed): void>
     */
    public static function amount(): array
    {
        return ['integer', MortgageRules::wholeNumber(), 'min:0', 'max:'.LineConverter::MAX_BASE_MINOR];
    }

    /**
     * What was borrowed from the start, in minor units: at most as much as can be owed on a loan.
     *
     * @return list<string|Closure(string, mixed, Closure(string): mixed): void>
     */
    public static function loanAmount(): array
    {
        return ['integer', MortgageRules::wholeNumber(), 'min:1', 'max:'.LineConverter::MAX_BASE_MINOR];
    }

    /**
     * @return list<string|KnownCurrency>
     */
    public static function currency(): array
    {
        return ['string', 'regex:/^[A-Z]{3}$/D', new KnownCurrency];
    }

    /**
     * The currency of the person's household. A closure and not `Rule::in()`, which Scramble would turn into a wrong `enum`.
     *
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    public static function baseCurrency(?User $user): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($user): void {
            if ($value !== $user?->householdOrFail()->base_currency) {
                $fail('validation.in')->translate(['attribute' => str_replace('_', ' ', $attribute)]);
            }
        };
    }

    /**
     * The yearly interest of a debt: a percent string from 0 to 100 with up to four decimals.
     *
     * @return list<string>
     */
    public static function rate(): array
    {
        return MortgageRules::rate();
    }

    /**
     * How much of a card's bill is paid: a percent string from 0 to 100 with up to two decimals.
     *
     * @return list<string>
     */
    public static function percent(): array
    {
        return MortgageRules::percent();
    }

    /**
     * A month as `YYYY-MM`, 1900 to 2100.
     *
     * @return list<string|Closure(string, mixed, Closure(string): mixed): void>
     */
    public static function month(): array
    {
        return MortgageRules::monthKey();
    }

    /**
     * A month that is one of those there can be something in: up to 12 after the present one.
     *
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    public static function notFarAhead(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match(MonthKey::PATTERN, $value) === 1 && $value > now()->startOfMonth()->addMonths(PersonalMonths::COMING)->format('Y-m')) {
                $fail(__('The month must be no more than 12 months ahead.'));
            }
        };
    }

    /**
     * The amount of an expense in minor units, with the limits of an entry in the ledger.
     *
     * @return list<string|Closure(string, mixed, Closure(string): mixed): void>
     */
    public static function expenseAmount(): array
    {
        return ['integer', MortgageRules::wholeNumber(), 'min:1', 'max:'.LedgerEntry::MAX_MINOR];
    }

    /**
     * The day of an expense, with the limits of an entry in the ledger.
     *
     * @return list<string|Closure(string, mixed, Closure(string): mixed): void>
     */
    public static function expenseDay(): array
    {
        return ['string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && $value > now()->addYear()->toDateString()) {
                $fail(__('The day must be no later than a year from today.'));
            }
        }];
    }

    /**
     * An exchange rate typed by hand: a decimal string above zero.
     *
     * @return list<string>
     */
    public static function exchangeRate(): array
    {
        return ['nullable', 'regex:/^(?!0+(?:\.0+)?$)\d{1,10}(?:\.\d{1,8})?$/D'];
    }
}
