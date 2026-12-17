<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\Rule;

final class StoreMemberIncomeRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $member = $this->route('member');

        return [
            /** The monthly income in minor units (öre, cent). */
            'amount_minor' => ['required', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            /** The ISO 4217 currency code in capitals; it must be the household's base currency. */
            'currency' => [
                'required',
                'string',
                'regex:/^[A-Z]{3}$/D',
                $this->isBaseCurrency(...),
            ],
            /** The first day this income is in force, `Y-m-d`; a member has one income per date. */
            'valid_from' => [
                'required',
                'string',
                'date_format:Y-m-d',
                'regex:/^[1-9]\d{3}-\d{2}-\d{2}$/D',
                Rule::unique('member_incomes', 'valid_from')->where('user_id', $member instanceof User ? $member->id : null),
            ],
        ];
    }

    /**
     * Only the currency of the caller's household is allowed. This is a closure rule, not `Rule::in()`, because
     * Scramble would turn an `in` list it cannot evaluate into a wrong `enum` in the API schema and the MCP manifest.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    private function isBaseCurrency(string $attribute, mixed $value, Closure $fail): void
    {
        $user = $this->user();
        $baseCurrency = $user instanceof User ? $user->householdOrFail()->base_currency : null;

        if ($value !== $baseCurrency) {
            $fail('validation.in')->translate(['attribute' => str_replace('_', ' ', $attribute)]);
        }
    }
}
