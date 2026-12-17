<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\AssumptionRules;
use App\Http\Rules\MortgageRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class StoreMortgageScenarioRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $mortgageId = $this->user()?->household?->mortgage?->id;

        return [
            /** The name of the scenario, unique in the mortgage. */
            'name' => ['required', 'string', 'max:255', Rule::unique('mortgage_scenarios', 'name')->where('mortgage_id', $mortgageId)],
            /** A note on what the scenario tries. */
            'note' => ['sometimes', 'nullable', ...MortgageRules::note()],
            ...AssumptionRules::rules($mortgageId),
        ];
    }

    /**
     * Each assumption has what its type needs and nothing that belongs to another.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => AssumptionRules::check($validator, $this->input('assumptions'))];
    }
}
