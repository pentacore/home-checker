<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateHouseholdRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The member who pays the bills, for the months opened from now on; must be an active manager of this household. */
            'payer_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('users', 'id')->where('household_id', $this->user()?->household_id),
            ],
            /** The transfer of a member on a share of the costs is rounded up to a multiple of this many minor units. */
            'transfer_rounding_minor' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
        ];
    }
}
