<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Api\TokenAbility;
use App\Api\TokenLifetime;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreApiTokenRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            // Only the named abilities, never the `*` wildcard: the abilities are not hierarchical.
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', 'distinct', Rule::enum(TokenAbility::class)],
            // How long the token works; the page selects 90 days.
            'expires_in' => ['required', 'string', Rule::enum(TokenLifetime::class)],
        ];
    }
}
