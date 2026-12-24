<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateMemberRequest extends FormRequest
{
    /**
     * The email and the role are refused, and left out of the documentation. By `missing` and not `prohibited`, which lets
     * an empty value by without a word.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The name the member is shown with. */
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            /** The language of the app for the member. */
            'locale' => ['sometimes', 'required', 'string', Rule::in(SetLocale::SUPPORTED)],
            /** @ignoreParam */
            'email' => ['missing'],
            /** @ignoreParam */
            'role' => ['missing'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = __('The email and role of a member can only be changed in the browser, under Settings > Members.');

        return ['email.missing' => $message, 'role.missing' => $message];
    }
}
