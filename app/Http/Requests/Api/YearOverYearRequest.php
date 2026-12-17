<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\MortgageRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class YearOverYearRequest extends FormRequest
{
    /**
     * The year to compare with the one before it, or null for the year of the latest closed month.
     */
    public function year(): ?int
    {
        $year = $this->validated('year');

        return is_numeric($year) ? (int) $year : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The calendar year, 1900 to 2100, compared with the year before it; the year of the latest closed month when left out.
             *
             * @query
             */
            'year' => ['sometimes', 'integer', MortgageRules::wholeNumber(), 'min:1900', 'max:2100'],
        ];
    }
}
