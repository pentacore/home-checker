<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use App\Money\Money;
use App\Personal\Debts\OlderBalances;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreOlderBalancesRequest extends FormRequest
{
    /**
     * @param  string  $currency  that of the debt
     * @return non-empty-array<string, Money> by month (`Y-m`)
     */
    public function balances(string $currency): array
    {
        $balances = [];

        // The rules want one at least.
        foreach (range(0, count($this->array('balances')) - 1) as $place) {
            $balances[$this->string("balances.{$place}.month")->toString()] = Money::of($this->integer("balances.{$place}.amount_minor"), $currency);
        }

        return $balances;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** What was owed in earlier months, 1 to 120 and no month twice. Those entered before for other months stay. */
            'balances' => ['required', 'array', 'list', 'min:1', 'max:'.OlderBalances::MOST_MONTHS_BACK],
            /** The month as `YYYY-MM`: before the first one of the debt, and at most 10 years back. */
            'balances.*.month' => ['required', 'distinct', ...PersonalRules::month()],
            /** What was owed then before the payment of the month, in minor units (öre, cent) of the debt's currency, without interest not yet paid. For a card the bill. */
            'balances.*.amount_minor' => ['required', ...PersonalRules::amount()],
        ];
    }
}
