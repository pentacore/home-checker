<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Money\Money;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePersonalPaymentPriceRequest extends FormRequest
{
    public function price(): PaymentPrice
    {
        return new PaymentPrice(
            MonthKey::parse($this->string('from')->toString()),
            Money::of($this->integer('amount_minor'), $this->string('currency')->toString()),
            PaymentInterval::from($this->string('interval')->toString()),
        );
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The amount of each payment in minor units (öre, cent) of `currency`. */
            'amount_minor' => ['required', ...PersonalRules::amount()],
            /** The ISO 4217 currency code in capitals of `amount_minor`. */
            'currency' => ['required', ...PersonalRules::currency()],
            /** How often it is paid at this price: `month`, `quarter`, `half_year`, `year` or `once`. */
            'interval' => ['required', Rule::enum(PaymentInterval::class)],
            /** The first month paid at this price as `YYYY-MM`, from the payment's first month up to its last. The later payments are counted from it. */
            'from' => ['required', ...PersonalRules::month()],
        ];
    }
}
