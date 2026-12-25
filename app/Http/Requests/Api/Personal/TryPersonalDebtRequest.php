<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class TryPersonalDebtRequest extends FormRequest
{
    use ChangesDebtPlan;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->planRules();
    }
}
