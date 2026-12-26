<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Personal\Debts\LoanDraft;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StoreDebtLoansRequest extends FormRequest
{
    use ReadsLoans;

    public function month(): CarbonImmutable
    {
        return MonthKey::parse($this->string('month')->toString());
    }

    /**
     * @param  string  $currency  that of the debt
     * @return non-empty-list<LoanDraft>
     */
    public function loans(string $currency): array
    {
        return $this->loansIn($currency);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The first month of the loans as `YYYY-MM`, whose payment their balances are before: from the first month of the debt on, and not a closed one. */
            'month' => ['required', ...PersonalRules::month()],
            ...$this->loanRules(),
        ];
    }
}
