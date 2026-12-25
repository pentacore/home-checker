<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ShowPersonalDebtRequest extends FormRequest
{
    /**
     * The first month to list; null for the first of the debt.
     */
    public function fromMonth(): ?CarbonImmutable
    {
        return $this->filled('from') ? MonthKey::parse($this->string('from')->toString()) : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The first month to list, `YYYY-MM`, 1900 to 2100; the first month of the debt when left out. The figures are of all of it all the same.
             *
             * @query
             */
            'from' => ['sometimes', ...PersonalRules::month()],
        ];
    }
}
