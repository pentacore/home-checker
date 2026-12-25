<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StorePersonalMonthRequest extends FormRequest
{
    /**
     * The first day of the month to open.
     */
    public function month(): CarbonImmutable
    {
        return MonthKey::parse($this->string('month')->toString());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The month to open as `YYYY-MM`: the current one, or one missed since the first the caller opened. */
            'month' => ['required', ...PersonalRules::month()],
        ];
    }
}
