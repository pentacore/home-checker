<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use App\Http\Rules\UsableCategory;
use App\Money\Money;
use App\Personal\PaymentDirection;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePersonalMonthLineRequest extends FormRequest
{
    use ReadsCategory;

    public function amount(): Money
    {
        return Money::of($this->integer('amount_minor'), $this->string('currency')->toString());
    }

    public function direction(): PaymentDirection
    {
        return PaymentDirection::from($this->string('direction')->toString());
    }

    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->toString() : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** What the line is, for example `Present`. */
            'name' => ['required', ...PersonalRules::name()],
            /** `out` for money the caller pays, `in` for money they get. */
            'direction' => ['required', Rule::enum(PaymentDirection::class)],
            /** The planned amount in minor units (öre, cent) of `currency`. */
            'amount_minor' => ['required', ...PersonalRules::amount()],
            /** The ISO 4217 currency code in capitals of `amount_minor`. */
            'currency' => ['required', ...PersonalRules::currency()],
            /** A note on the line. */
            'note' => ['sometimes', ...PersonalRules::comment()],
            /** What the money goes to, one of the household's categories that is not removed. Null or left out for none. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), null)],
        ];
    }
}
