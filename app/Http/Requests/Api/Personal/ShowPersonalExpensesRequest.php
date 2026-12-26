<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A month to look at, of the caller's own expenses or overview or of what someone shares.
 */
final class ShowPersonalExpensesRequest extends FormRequest
{
    /**
     * The first day of the month that was asked for, the present one when none was.
     */
    public function month(): CarbonImmutable
    {
        return $this->filled('month') ? MonthKey::parse($this->string('month')->toString()) : CarbonImmutable::now()->startOfMonth();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The month, `YYYY-MM`, from 1900 to 12 months ahead; the present one when left out.
             *
             * @query
             */
            'month' => ['sometimes', 'required', ...PersonalRules::month(), PersonalRules::notFarAhead()],
        ];
    }
}
