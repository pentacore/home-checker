<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\MonthKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ForecastRequest extends FormRequest
{
    /** The most months a forecast covers: 20 years. */
    public const int MAX_MONTHS = 240;

    /** The months a forecast covers when `months` is left out. */
    public const int DEFAULT_MONTHS = 12;

    /**
     * The first month of the forecast: the first day of `from`, or of the current month when `from` is left out.
     */
    public function firstMonth(): CarbonImmutable
    {
        $from = $this->validated('from');

        return is_string($from) ? MonthKey::parse($from) : now()->startOfMonth();
    }

    /**
     * How many months the forecast covers.
     */
    public function monthCount(): int
    {
        $months = $this->validated('months');

        return is_numeric($months) ? (int) $months : self::DEFAULT_MONTHS;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The first month of the forecast as `YYYY-MM`; the current month when left out.
             *
             * @query
             */
            'from' => ['sometimes', 'string', 'regex:'.MonthKey::PATTERN],
            /**
             * How many months to plan from `from`, 1 to 240; 12 when left out.
             *
             * @query
             */
            'months' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_MONTHS],
        ];
    }
}
