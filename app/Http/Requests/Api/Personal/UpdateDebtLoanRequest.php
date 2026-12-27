<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateDebtLoanRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The new name. Required when `is_new` is left out. */
            'name' => [Rule::requiredIf(! $this->has('is_new')), ...PersonalRules::name()],
            /** Whether the loan was taken in its first month, and not only followed from then. Only the history goes by it, so it can be changed whatever is closed. Refused as true for a loan that came with a move, and for one the debt began with while the debt has older balances. */
            'is_new' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
