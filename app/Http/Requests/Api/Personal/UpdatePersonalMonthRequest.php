<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdatePersonalMonthRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** What the caller was really paid that month, in minor units of the household's base currency. Null takes it away, so that the planned pay counts again. Left out, it stays as it is. */
            'pay_actual_minor' => ['sometimes', 'nullable', ...PersonalRules::amount()],
        ];
    }
}
