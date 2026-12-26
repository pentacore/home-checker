<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Http\Rules\UsableCategory;
use App\Money\Money;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PaymentPrice;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePersonalPaymentRequest extends FormRequest
{
    use ReadsCategory;

    public function direction(): PaymentDirection
    {
        return PaymentDirection::from($this->string('direction')->toString());
    }

    /**
     * What the payment costs from its first month on.
     */
    public function price(): PaymentPrice
    {
        return new PaymentPrice(
            MonthKey::parse($this->string('first_month')->toString()),
            Money::of($this->integer('amount_minor'), $this->string('currency')->toString()),
            PaymentInterval::from($this->string('interval')->toString()),
        );
    }

    public function comment(): ?string
    {
        return $this->filled('comment') ? $this->string('comment')->toString() : null;
    }

    public function lastMonth(): ?CarbonImmutable
    {
        return $this->filled('last_month') ? MonthKey::parse($this->string('last_month')->toString()) : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** What the payment is, for example `Gym`. */
            'name' => ['required', ...PersonalRules::name()],
            /** `out` for money the caller pays, `in` for money they get besides their pay, such as a benefit. It cannot be changed afterwards. */
            'direction' => ['required', Rule::enum(PaymentDirection::class)],
            /** The amount of each payment in minor units (öre, cent) of `currency`. */
            'amount_minor' => ['required', ...PersonalRules::amount()],
            /** The ISO 4217 currency code in capitals of `amount_minor`. */
            'currency' => ['required', ...PersonalRules::currency()],
            /** How often it is paid: `month`, `quarter`, `half_year`, `year` or `once`. */
            'interval' => ['required', Rule::enum(PaymentInterval::class)],
            /** The month of the first payment as `YYYY-MM`; it may lie in the past, and the later payments are counted from it. */
            'first_month' => ['required', ...PersonalRules::month()],
            /** The last month a payment can fall due, as `YYYY-MM`. Null or left out when there is no end. */
            'last_month' => ['sometimes', 'nullable', ...PersonalRules::month()],
            /** A comment, shown wherever the payment is. */
            'comment' => ['sometimes', ...PersonalRules::comment()],
            /** What the money goes to, one of the household's categories that is not removed. Null or left out for none. It can always be changed. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), null)],
            /** Whether those the caller shares picked payments with see this one. Default false, and never true for `in`. */
            'shared' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
