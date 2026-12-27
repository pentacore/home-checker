<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Money\Money;
use App\Personal\Debts\LoanEditor;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreDebtLoanBalancesRequest extends FormRequest
{
    public function month(): CarbonImmutable
    {
        return MonthKey::parse($this->string('month')->toString());
    }

    /**
     * @param  string  $currency  that of the debt
     * @return array<string, Money> by the loan's id, in small letters
     */
    public function balances(string $currency): array
    {
        $balances = [];

        foreach (array_keys(array_values($this->array('balances'))) as $place) {
            $balances[$this->string("balances.{$place}.loan_id")->lower()->toString()] = Money::of($this->integer("balances.{$place}.balance_minor"), $currency);
        }

        return $balances;
    }

    /**
     * What is new borrowing in the balances it was told for.
     *
     * @param  string  $currency  that of the debt
     * @return array<string, Money> by the loan's id, in small letters
     */
    public function borrowed(string $currency): array
    {
        $borrowed = [];

        foreach (array_keys(array_values($this->array('balances'))) as $place) {
            if ($this->has("balances.{$place}.borrowed_minor")) {
                $borrowed[$this->string("balances.{$place}.loan_id")->lower()->toString()] = Money::of($this->integer("balances.{$place}.borrowed_minor"), $currency);
            }
        }

        return $borrowed;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The month the balances are for as `YYYY-MM`: from the first month of each loan on, and not a closed one. */
            'month' => ['required', ...PersonalRules::month()],
            /** The new balances, 1 to 20 and no loan twice. A loan that is left out goes on as it was. */
            'balances' => ['required', 'array', 'list', 'min:1', 'max:'.LoanEditor::MAX_LOANS],
            /** The id of one of the loans of the debt. */
            'balances.*.loan_id' => ['required', 'uuid', 'distinct:ignore_case'],
            /** What is owed on the loan before the payment of `month`, in minor units of the debt's currency, without interest not yet paid. 0 when it is paid off; above 0 brings a cleared one back. */
            'balances.*.balance_minor' => ['required', ...PersonalRules::amount()],
            /** How much of the balance is new borrowing since the month before, in minor units; 0 when left out, also in place of one that had some. Only the history goes by it. Not with the first balance of a loan. */
            'balances.*.borrowed_minor' => ['sometimes', 'required', ...PersonalRules::amount()],
        ];
    }
}
