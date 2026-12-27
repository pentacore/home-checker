<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Http\Rules\UsableCategory;
use App\Money\Money;
use App\Personal\Debts\DebtDraft;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtRate;
use App\Personal\Debts\PaymentWay;
use App\Personal\PaymentInterval;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePersonalDebtRequest extends FormRequest
{
    use ReadsCategory;
    use ReadsDebtPlan;

    /**
     * The debt with its first balance, and its rate and plan from the same month.
     */
    public function draft(): DebtDraft
    {
        $month = MonthKey::parse($this->string('month')->toString());

        return new DebtDraft(
            $this->string('name')->toString(),
            DebtKind::from($this->string('kind')->toString()),
            Money::of($this->integer('balance_minor'), $this->string('currency')->toString()),
            $month,
            new DebtRate($month, $this->string('percent')->toString(), $this->integer('fee_minor')),
            $this->planFrom($month),
            $this->filled('comment') ? $this->string('comment')->toString() : null,
            $this->boolean('shared'),
            $this->categoryId(),
            choosesCategory: $this->has('category_id'),
            isNew: $this->boolean('is_new'),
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
            /** What the debt is, for example `Car loan`. */
            'name' => ['required', ...PersonalRules::name()],
            /** `card` for a credit card, `student` for a student loan, `instalment` for something paid by instalments, `loan` for any other. It cannot be changed afterwards. Several loans with one payment for all, the kind `collected`, are added as a collected debt instead. */
            'kind' => ['bail', 'required', $this->notCollected(), Rule::enum(DebtKind::class)->except([DebtKind::Collected])],
            /** The ISO 4217 currency code in capitals of every amount of the debt. It cannot be changed afterwards. */
            'currency' => ['required', ...PersonalRules::currency()],
            /** The month of the balance as `YYYY-MM`, where the rate and the plan start too: the current one, or the next when this month's payment is already made. */
            'month' => ['required', ...PersonalRules::month()],
            /** What is owed before the payment of `month`, in minor units (öre, cent): what the lender shows as the debt, without interest not yet paid. For a card the bill, which already holds its interest. */
            'balance_minor' => ['required', ...PersonalRules::amount()],
            /** The yearly interest in percent as a string from `0` to `100` with up to four decimals, for example `12` or `6.25`. */
            'percent' => ['required', ...PersonalRules::rate()],
            /** The fee of each payment, in minor units. Default 0. */
            'fee_minor' => ['sometimes', 'required', ...PersonalRules::amount()],
            /** How it is paid: `same` for a fixed amount with interest and fee in it, `straight` for a fixed amortisation with them on top (not for a card), `full` for the whole bill of a card, `lowest` for a percent of the bill of a card, at least an amount. */
            'way' => ['required', Rule::enum(PaymentWay::class)->except([PaymentWay::Minimum])],
            /** In minor units of the debt's currency: each payment with `same`, the amortisation with `straight`, the least that is paid with `lowest`. Required but with `full`, which does not use it. */
            'amount_minor' => ['required_unless:way,full', 'nullable', ...PersonalRules::amount()],
            /** With `lowest` only, and then required: how much of the bill is paid, in percent as a string from `0` to `100` with up to two decimals, for example `3.5`. */
            'lowest_percent' => ['required_if:way,lowest', 'prohibited_unless:way,lowest', 'nullable', ...PersonalRules::percent()],
            /** How often it is paid: `month`, or `quarter` for a debt that is not a card. */
            'interval' => ['required', Rule::enum(PaymentInterval::class)->only([PaymentInterval::Month, PaymentInterval::Quarter])],
            /** The month of the first payment as `YYYY-MM`, not before `month`; the later ones are counted from it. */
            'due_from' => ['required', ...PersonalRules::month()],
            /** In minor units of the debt's currency: the new purchases expected on the card each month. Required for a card, where 0 means that the forecast is counted without new purchases. Any other debt has none. */
            'purchases_minor' => ['required_if:kind,card', ...PersonalRules::amount()],
            /** A comment, shown wherever the debt is. */
            'comment' => ['sometimes', ...PersonalRules::comment()],
            /** Whether the debt was taken in `month`, and not only followed from then: its history then counts the first balance as new debt. Default false. */
            'is_new' => ['sometimes', 'required', 'boolean'],
            /** What the payments go to, one of the household's categories that is not removed; null for none. Left out, the debt gets the category of debts when the household has it. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), null)],
            /** Whether those the caller shares picked payments with see the payment of this debt, as any other payment and without the balance. The last payment is what was left, and with straight amortisation the amounts tell roughly what is owed. Default false, and never true for a card. */
            'shared' => ['sometimes', 'required', 'boolean'],
            /** The id of one of the caller's own payments that this debt takes the place of, so that nothing is counted twice. It ends before `due_from`, or is deleted when nothing of it is left. It must be money out in the same currency. */
            'replaces_payment_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    /**
     * Collected loans have balances and rates of their own, which this request has no place for.
     *
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    private function notCollected(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === DebtKind::Collected->value) {
                $fail(__('Loans that are paid together are added in another way: POST /api/v1/me/personal/collected-debts, or the tool homechecker_personal_collected_debts_create.'));
            }
        };
    }
}
