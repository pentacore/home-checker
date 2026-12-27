<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use App\Money\Money;
use App\Personal\Debts\DebtEditor;
use App\Personal\Debts\LoanDraft;
use App\Personal\Debts\LoanEditor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Loans that are paid together as they are first entered, and the debts that some of them were before: the same fields with a
 * new debt as added to one there is.
 *
 * @phpstan-require-extends FormRequest
 */
trait ReadsLoans
{
    /**
     * The ids of the debts that move, in small letters; whose they are is for the caller to ask.
     *
     * @return list<string>
     */
    public function movedDebtIds(): array
    {
        return array_map(fn (int $place): string => $this->string('move_debt_ids.'.$place)->lower()->toString(), array_keys(array_values($this->array('move_debt_ids'))));
    }

    /**
     * @return non-empty-list<LoanDraft>
     */
    private function loansIn(string $currency): array
    {
        $loan = fn (int $place): LoanDraft => new LoanDraft(
            $this->string("loans.{$place}.name")->toString(),
            Money::of($this->integer("loans.{$place}.balance_minor"), $currency),
            $this->string("loans.{$place}.percent")->toString(),
            $this->integer("loans.{$place}.minimum_minor"),
            $this->boolean("loans.{$place}.came_with_move"),
            $this->boolean("loans.{$place}.is_new"),
        );

        // The rules want one loan at least.
        return array_map($loan, range(0, count($this->array('loans')) - 1));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    private function loanRules(): array
    {
        return [
            /** The loans, 1 to 20, and no more than 20 in the debt. Of two at the same interest, the one added first is paid first. */
            'loans' => ['required', 'array', 'list', 'min:1', 'max:'.LoanEditor::MAX_LOANS],
            /** What the loan is, for example `Loan A`. */
            'loans.*.name' => ['required', ...PersonalRules::name()],
            /** What is owed on the loan before the payment of `month`, in minor units (öre, cent) of the debt's currency, without interest not yet paid. */
            'loans.*.balance_minor' => ['required', ...PersonalRules::amount()],
            /** The yearly interest in percent as a string from `0` to `100` with up to four decimals, for example `12` or `6.25`. */
            'loans.*.percent' => ['required', ...PersonalRules::rate()],
            /** The least that is paid on the loan each month, with the interest in it, in minor units. 0 when left out, which only a debt paid by a fixed amount can have. */
            'loans.*.minimum_minor' => ['sometimes', 'required', ...PersonalRules::amount()],
            /** Whether the loan was, or was part of, a debt in `move_debt_ids`. Default false. At least one loan is when debts move, and none otherwise. */
            'loans.*.came_with_move' => ['sometimes', 'required', 'boolean'],
            /** Whether the loan was taken in `month`, and not only followed from then: the history then counts its first balance as new debt. Default false, and never true for one that came with a move. */
            'loans.*.is_new' => ['sometimes', 'required', 'boolean'],
            /** The ids of the caller's own debts that these loans take the place of: from `month` on they make no lines and owe nothing, so that nothing is counted twice. Each is in the same currency, not made of loans or moved already, and has nothing closed, paid, entered or bought in `month` or later. */
            'move_debt_ids' => ['sometimes', 'array', 'list', 'max:'.DebtEditor::MAX_DEBTS],
            'move_debt_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ];
    }
}
