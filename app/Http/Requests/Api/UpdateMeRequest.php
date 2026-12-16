<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateMeRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The language of the app for the signed-in person. */
            'locale' => ['required', 'string', Rule::in(SetLocale::SUPPORTED)],
        ];
    }
}
