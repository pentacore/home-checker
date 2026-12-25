<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StorePersonalDebtBalanceRequest extends FormRequest
{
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
            /** The month the balance is for as `YYYY-MM`, from the first month of the debt on. */
            'month' => ['required', ...PersonalRules::month()],
            /** What is owed before the payment of `month`, in minor units of the debt's currency: what the lender shows as the debt, without interest not yet paid. For a card the bill, which already holds its interest. 0 when nothing is owed any more. */
            'balance_minor' => ['required', ...PersonalRules::amount()],
        ];
    }
}
