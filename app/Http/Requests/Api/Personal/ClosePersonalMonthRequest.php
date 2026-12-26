<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ClosePersonalMonthRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** Whether the caller knows that the household's part can still change, because the household's month is open or not opened, and that expenses still to come in the month count as paid. Default false, which is refused with a 422 when either is so. */
            'confirmed' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
