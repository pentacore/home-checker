<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\AssumptionRules;
use App\Http\Rules\MortgageRules;
use App\Mortgage\MortgageScenario;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateMortgageScenarioRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $scenario = $this->scenario();

        return [
            /** The name of the scenario, unique in the mortgage. */
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('mortgage_scenarios', 'name')->where('mortgage_id', $scenario?->mortgage_id)->ignore($scenario?->id)],
            /** A note on what the scenario tries; null clears it. */
            'note' => ['sometimes', 'nullable', ...MortgageRules::note()],
            ...AssumptionRules::rules($scenario?->mortgage_id),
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

    /**
     * The scenario of the route, null when there is none.
     * Not in `rules()`, where Typefinder warns of the branch (https://github.com/pentacore/Laravel-Typefinder/issues/426).
     */
    private function scenario(): ?MortgageScenario
    {
        $scenario = $this->route('scenario');

        return $scenario instanceof MortgageScenario ? $scenario : null;
    }
}
