<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Http\Rules\UsableCategory;
use App\Personal\Debts\CollectedDraft;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\PaymentWay;
use App\Personal\PaymentInterval;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreCollectedDebtRequest extends FormRequest
{
    use ReadsCategory;
    use ReadsLoans;

    /**
     * The debt with its first loans, and its plan from the same month. It is paid every month, from the first.
     */
    public function draft(): CollectedDraft
    {
        $month = MonthKey::parse($this->string('month')->toString());
        $currency = $this->string('currency')->toString();

        return new CollectedDraft(
            $this->string('name')->toString(),
            $currency,
            $month,
            $this->loansIn($currency),
            new DebtPlan($month, PaymentWay::from($this->string('way')->toString()), $this->integer('amount_minor'), null, PaymentInterval::Month, $month, 0),
            $this->filled('comment') ? $this->string('comment')->toString() : null,
            $this->boolean('shared'),
            $this->categoryId(),
            choosesCategory: $this->has('category_id'),
        );
    }

    /**
     * The payment the debt takes the place of; null for none.
     */
    public function replacedPaymentId(): ?string
    {
        return $this->filled('replaces_payment_id') ? $this->string('replaces_payment_id')->toString() : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** What the debt is, such as who sends the invoice. */
            'name' => ['required', ...PersonalRules::name()],
            /** The ISO 4217 currency code in capitals of every amount of the debt and its loans. It cannot be changed afterwards. */
            'currency' => ['required', ...PersonalRules::currency()],
            /** The month of the balances as `YYYY-MM`, where the payments start too: the current one, or the next when this month's payment is already made. */
            'month' => ['required', ...PersonalRules::month()],
            ...$this->loanRules(),
            /** How it is paid, every month: `same` for a fixed amount for all the loans, which stays when one is cleared, or `minimum` for the minimums of those not cleared, which then all need one above 0. */
            'way' => ['required', Rule::enum(PaymentWay::class)->only([PaymentWay::Same, PaymentWay::Minimum])],
            /** With `same`, and then required: each payment for all the loans together, in minor units. It may be less than their minimums, but then say so. Not used with `minimum`. */
            'amount_minor' => ['required_if:way,same', 'nullable', ...PersonalRules::amount()],
            /** A comment, shown wherever the debt is. */
            'comment' => ['sometimes', ...PersonalRules::comment()],
            /** What the payments go to, one of the household's categories that is not removed; null for none. Left out, the debt gets the category of debts when the household has it. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), null)],
            /** Whether those the caller shares picked payments with see the payment of this debt, as any other payment: not that it is made of loans, nor the balances. Default false. */
            'shared' => ['sometimes', 'required', 'boolean'],
            /** The id of one of the caller's own payments that this debt takes the place of, so that nothing is counted twice. It ends before `month`, or is deleted when nothing of it is left. It must be money out in the same currency. */
            'replaces_payment_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }
}
