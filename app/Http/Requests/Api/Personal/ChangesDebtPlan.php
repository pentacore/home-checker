<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\PaymentWay;
use App\Personal\Exceptions\PersonalChangeRefused;
use App\Personal\PaymentInterval;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Another way of paying a debt from a month on: the same fields whether it is tried or stored.
 *
 * @phpstan-require-extends FormRequest
 */
trait ChangesDebtPlan
{
    use ReadsDebtPlan;

    public function plan(): DebtPlan
    {
        return $this->planFrom(MonthKey::parse($this->string('from')->toString()));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    private function planRules(): array
    {
        return [
            /** The first month it is paid this way as `YYYY-MM`: from the first month of the debt on, and not one whose payment is entered or that is closed. */
            'from' => ['required', ...PersonalRules::month()],
            /** How it is paid: `same` for a fixed amount with interest and fee in it, `straight` for a fixed amortisation with them on top (not for a card), `full` for the whole bill of a card, `lowest` for a percent of the bill of a card, at least an amount, `minimum` for the minimums of the loans of a collected debt. A collected debt takes `same`, for all its loans together, and `minimum`. */
            'way' => ['required', Rule::enum(PaymentWay::class), $this->minimumOnlyForLoans()],
            /** In minor units of the debt's currency: each payment with `same`, the amortisation with `straight`, the least that is paid with `lowest`. Required but with `full` and `minimum`, which do not use it. */
            'amount_minor' => ['required_unless:way,'.implode(',', $this->waysWithoutAmount()), 'nullable', ...PersonalRules::amount()],
            /** With `lowest` only, and then required: how much of the bill is paid, in percent as a string from `0` to `100` with up to two decimals, for example `3.5`. */
            'lowest_percent' => ['required_if:way,lowest', 'prohibited_unless:way,lowest', 'nullable', ...PersonalRules::percent()],
            /** How often it is paid: `month`, or `quarter` for a debt that is not a card or a collected one. Required, but for a collected debt, which is paid every month. */
            'interval' => [Rule::requiredIf(! $this->isForLoans()), Rule::enum(PaymentInterval::class)->only([PaymentInterval::Month, PaymentInterval::Quarter])],
            /** The month of a payment as `YYYY-MM`, from which the later ones are counted, not before `from`. To keep the months of a quarterly payment, give the one already due next (`next_due` of the debt). Required, but for a collected debt, where it is always `from`. */
            'due_from' => [Rule::requiredIf(! $this->isForLoans()), ...PersonalRules::month()],
            /** In minor units of the debt's currency: the new purchases expected on the card each month. Required for a card, where 0 means that the forecast is counted without new purchases. Any other debt has none. */
            'purchases_minor' => [Rule::requiredIf($this->isForCard()), ...PersonalRules::amount()],
        ];
    }

    /**
     * As the refusal of a missing amount names them: `minimum` only for a debt that can be paid so. On any other the way itself
     * is refused, so that the amount is not asked for.
     *
     * @return non-empty-list<string>
     */
    private function waysWithoutAmount(): array
    {
        $namesMinimum = $this->isForLoans() || $this->input('way') === PaymentWay::Minimum->value;

        return [PaymentWay::Full->value, ...($namesMinimum ? [PaymentWay::Minimum->value] : [])];
    }

    /**
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    private function minimumOnlyForLoans(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === PaymentWay::Minimum->value && ! $this->isForLoans()) {
                $fail(PersonalChangeRefused::wayDoesNotFit()->getMessage());
            }
        };
    }
}
