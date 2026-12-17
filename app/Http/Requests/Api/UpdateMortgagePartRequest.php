<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\MortgageRules;
use App\Mortgage\MortgageLimits;
use App\Mortgage\MortgagePart;
use App\Mortgage\RateType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateMortgagePartRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $part = $this->route('part');
        $part = $part instanceof MortgagePart ? $part : null;

        return [
            /** The name of the loan part, unique in the mortgage. */
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('mortgage_parts', 'name')->where('mortgage_id', $part?->mortgage_id)->ignore($part?->id),
            ],
            /** `fixed` or `variable`. A part that becomes `variable` must have no binding end: send `rate_binding_ends_on` as null with it. */
            'rate_type' => ['sometimes', 'required', Rule::enum(RateType::class)],
            /** The last day the rate is bound, `Y-m-d`, not before the opening month. Only for a `fixed` part; null clears it. */
            'rate_binding_ends_on' => [
                'sometimes',
                'nullable',
                ...MortgageRules::date(),
                'after_or_equal:'.($part instanceof MortgagePart ? $part->opening_month->toDateString() : MortgageLimits::EARLIEST_DATE),
            ],
            /** Where the part is listed among the others, lowest first. */
            'sort_order' => ['sometimes', 'integer', MortgageRules::wholeNumber(), 'min:0', 'max:'.MortgageLimits::MAX_SORT_ORDER],
        ];
    }

    /**
     * A variable part has no binding end, whether the request sends the type, the date or only one of them.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $part = $this->route('part');

                if (! $part instanceof MortgagePart || $validator->errors()->hasAny(['rate_type', 'rate_binding_ends_on'])) {
                    return;
                }

                $type = $this->has('rate_type') ? RateType::tryFrom((string) $this->input('rate_type')) : $part->rate_type;
                $binding = $this->has('rate_binding_ends_on') ? $this->input('rate_binding_ends_on') : $part->rate_binding_ends_on;

                if ($type === RateType::Variable && $binding !== null) {
                    $validator->errors()->add('rate_binding_ends_on', __('A variable rate has no binding end: send it as null.'));
                }
            },
        ];
    }
}
