<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Money\Money;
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
     * @param  string  $currency  that of the debt
     */
    public function borrowed(string $currency): ?Money
    {
        return $this->has('borrowed_minor') ? Money::of($this->integer('borrowed_minor'), $currency) : null;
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
            /** How much of the balance is new borrowing since the month before, in minor units; 0 when left out, also in place of one that had some. Only the history goes by it, as far as the balance is above the forecast: the rest of the difference is a correction there. Not for a card, whose bills tell what was bought, nor with the first balance. */
            'borrowed_minor' => ['sometimes', 'required', ...PersonalRules::amount()],
        ];
    }
}
