<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StorePersonalPayRequest extends FormRequest
{
    public function amount(): Money
    {
        return Money::of($this->integer('amount_minor'), $this->string('currency')->toString());
    }

    /**
     * The first month the pay is in force.
     */
    public function from(): CarbonImmutable
    {
        return MonthKey::parse($this->string('from')->toString());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The pay after tax each month, in minor units (öre, cent). */
            'amount_minor' => ['required', ...PersonalRules::amount()],
            /** The ISO 4217 currency code in capitals; it must be the household's base currency. */
            'currency' => ['required', 'string', PersonalRules::baseCurrency($this->user())],
            /** The first month at this pay as `YYYY-MM`. */
            'from' => ['required', ...PersonalRules::month()],
        ];
    }
}
