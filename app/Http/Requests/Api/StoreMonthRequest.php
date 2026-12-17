<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\MonthKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreMonthRequest extends FormRequest
{
    /**
     * The first day of the month to open.
     */
    public function month(): CarbonImmutable
    {
        $month = $this->validated('month');

        return MonthKey::parse(is_string($month) ? $month : '');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The month to open as `YYYY-MM`: the current month or an earlier one. */
            'month' => ['required', 'string', 'regex:'.MonthKey::PATTERN],
        ];
    }
}
