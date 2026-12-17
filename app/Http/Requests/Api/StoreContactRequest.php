<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreContactRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The name of the contact, unique in the household. */
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('contacts', 'name')->where('household_id', $this->user()?->household_id),
            ],
        ];
    }
}
