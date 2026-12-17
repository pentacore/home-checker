<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Households\Contact;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateContactRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $contact = $this->route('contact');

        return [
            /** The new name of the contact, unique in the household. */
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('contacts', 'name')
                    ->where('household_id', $this->user()?->household_id)
                    ->ignore($contact instanceof Contact ? $contact->id : null),
            ],
        ];
    }
}
