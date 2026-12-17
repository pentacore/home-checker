<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\MortgageRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateMortgageRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The name of the mortgage. */
            'name' => ['required', 'string', 'max:255'],
            /** Whether the loan is exempt from the amortisation requirement, which hides the requirement. Left as it is when left out; false for a new mortgage. */
            'exempt_from_requirement' => ['sometimes', 'boolean'],
            /** A free note; null clears it. Left as it is when left out. */
            'note' => ['sometimes', 'nullable', ...MortgageRules::note()],
        ];
    }
}
