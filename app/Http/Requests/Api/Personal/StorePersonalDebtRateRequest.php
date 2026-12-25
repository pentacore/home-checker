<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Personal\Debts\DebtRate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StorePersonalDebtRateRequest extends FormRequest
{
    public function rate(): DebtRate
    {
        return new DebtRate(
            MonthKey::parse($this->string('from')->toString()),
            $this->string('percent')->toString(),
            $this->integer('fee_minor'),
        );
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The first month at this rate as `YYYY-MM`: from the first month of the debt on, and not one whose payment is entered or that is closed. */
            'from' => ['required', ...PersonalRules::month()],
            /** The yearly interest in percent as a string from `0` to `100` with up to four decimals, for example `12` or `6.25`. */
            'percent' => ['required', ...PersonalRules::rate()],
            /** The fee of each payment from then on, in minor units of the debt's currency; 0 for none. */
            'fee_minor' => ['required', ...PersonalRules::amount()],
        ];
    }
}
