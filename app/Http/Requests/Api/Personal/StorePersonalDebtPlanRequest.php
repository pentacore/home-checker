<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StorePersonalDebtPlanRequest extends FormRequest
{
    use ChangesDebtPlan;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...$this->planRules(),
            /** Whether every plan that starts later goes too, so that this one applies from then on. Default false, which keeps them. */
            'replace_later' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
