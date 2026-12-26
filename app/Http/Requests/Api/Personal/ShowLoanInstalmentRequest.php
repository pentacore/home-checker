<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\MortgageRules;
use App\Http\Rules\PersonalRules;
use App\Personal\Debts\LoanInstalment;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ShowLoanInstalmentRequest extends FormRequest
{
    public function instalment(): LoanInstalment
    {
        return LoanInstalment::of(
            $this->integer('original_minor'),
            $this->string('percent')->toString(),
            $this->integer('months'),
            $this->integer('paid'),
        );
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** What was borrowed from the start, in minor units (öre, cent), above 0. */
            'original_minor' => ['required', ...PersonalRules::loanAmount()],
            /** The ISO 4217 currency code in capitals of the amounts. */
            'currency' => ['required', ...PersonalRules::currency()],
            /** The nominal yearly interest, not the effective one, in percent as a string from `0` to `100` with up to four decimals, for example `12` or `6.25`. */
            'percent' => ['required', ...PersonalRules::rate()],
            /** The whole time the loan is paid off in, from its first payment and not what is left of it, in months. */
            'months' => ['required', 'integer', MortgageRules::wholeNumber(), 'min:1', 'max:'.LoanInstalment::MAX_MONTHS],
            /** How many payments are made already, at most `months`. Default 0. */
            'paid' => ['sometimes', 'required', 'integer', MortgageRules::wholeNumber(), 'min:0', $this->notAbove('months')],
        ];
    }

    /**
     * No more than another field. When that one is wrong or missing, only it is blamed.
     *
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    private function notAbove(string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field): void {
            $most = filter_var($this->input($field), FILTER_VALIDATE_INT);

            if ($most !== false && $most > 0 && is_numeric($value) && (int) $value > $most) {
                $fail('validation.max.numeric')->translate(['max' => $most]);
            }
        };
    }
}
