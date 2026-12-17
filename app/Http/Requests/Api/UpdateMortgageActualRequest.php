<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\MonthKey;
use App\Http\Rules\MortgageRules;
use App\Mortgage\MortgagePart;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

final class UpdateMortgageActualRequest extends FormRequest
{
    /**
     * The first day of the month of the `{month}` route parameter, which the route binding has already turned into it.
     *
     * @throws InvalidArgumentException when the parameter is neither a bound month nor a month key
     */
    public function month(): CarbonImmutable
    {
        $month = $this->route('month');

        return $month instanceof CarbonImmutable ? $month : MonthKey::parse(is_string($month) ? $month : '');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The interest the bank charged for the month, in minor units (öre) of the household's base currency; 0 up to 1 000 000 000 000. */
            'interest_minor' => ['required', ...MortgageRules::minor()],
            /** The amount amortised in the month, in minor units (öre) of the household's base currency; 0 up to 1 000 000 000 000. */
            'amortisation_minor' => ['required', ...MortgageRules::minor()],
            /** A free note, for example where the figures come from; null or left out clears it. */
            'note' => ['nullable', ...MortgageRules::note()],
        ];
    }

    /**
     * The month is one the part existed in and the bank can have reported: from its opening month to the current month.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $month = $this->month();
                $part = $this->route('part');

                // From the part's opening month (itself from 1900) to the current month: no year outside 1900 to 2100 gets through.
                if ($month->toDateString() > now()->startOfMonth()->toDateString()) {
                    $validator->errors()->add('month', __('An actual cannot be for a month that has not begun.'));
                } elseif ($part instanceof MortgagePart && $month->toDateString() < $part->opening_month->toDateString()) {
                    $validator->errors()->add('month', __('An actual cannot be for a month before the part opened.'));
                }
            },
        ];
    }
}
