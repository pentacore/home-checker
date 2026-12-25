<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Costs\LineConverter;
use App\Models\User;
use App\Personal\PersonalLimits;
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
}
