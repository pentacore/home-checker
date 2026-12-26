<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Personal\Debts\LoanRate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreDebtLoanTermsRequest extends FormRequest
{
    public function terms(): LoanRate
    {
        return new LoanRate(
            MonthKey::parse($this->string('from')->toString()),
            $this->string('percent')->toString(),
            $this->integer('minimum_minor'),
        );
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The first month with these terms as `YYYY-MM`: from the first month of the loan on, and not one whose payment is entered or that is closed. */
            'from' => ['required', ...PersonalRules::month()],
            /** The yearly interest in percent as a string from `0` to `100` with up to four decimals, for example `12` or `6.25`. Give the one it has to change only the minimum. */
            'percent' => ['required', ...PersonalRules::rate()],
            /** The least that is paid on the loan each month from then on, with the interest in it, in minor units of the debt's currency. Give the one it has to change only the interest. 0 for none, which only a debt paid by a fixed amount can have. */
            'minimum_minor' => ['required', ...PersonalRules::amount()],
        ];
    }
}
