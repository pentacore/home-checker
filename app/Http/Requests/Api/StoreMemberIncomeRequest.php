<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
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
            /** The ISO 4217 currency code in capitals. */
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            /** The first day this income is in force, `Y-m-d`; a member has one income per date. */
            'valid_from' => [
                'required',
                'date_format:Y-m-d',
                Rule::unique('member_incomes', 'valid_from')->where('user_id', $member instanceof User ? $member->id : null),
            ],
        ];
    }
}
