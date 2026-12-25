<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use App\Personal\Debts\DebtPlan;
use App\Personal\Debts\PaymentWay;
use App\Personal\PaymentInterval;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePersonalDebtPlanRequest extends FormRequest
{
    use ReadsDebtPlan;

    public function plan(): DebtPlan
    {
        return $this->planFrom(MonthKey::parse($this->string('from')->toString()));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The first month it is paid this way as `YYYY-MM`: from the first month of the debt on, and not one whose payment is entered or that is closed. */
            'from' => ['required', ...PersonalRules::month()],
            /** How it is paid: `same` for a fixed amount with interest and fee in it, `straight` for a fixed amortisation with them on top (not for a card), `full` for the whole bill of a card, `lowest` for a percent of the bill of a card, at least an amount. */
            'way' => ['required', Rule::enum(PaymentWay::class)],
            /** In minor units of the debt's currency: each payment with `same`, the amortisation with `straight`, the least that is paid with `lowest`. Required but with `full`, which does not use it. */
            'amount_minor' => ['required_unless:way,full', 'nullable', ...PersonalRules::amount()],
            /** With `lowest` only, and then required: how much of the bill is paid, in percent as a string from `0` to `100` with up to two decimals, for example `3.5`. */
            'lowest_percent' => ['required_if:way,lowest', 'prohibited_unless:way,lowest', 'nullable', ...PersonalRules::percent()],
            /** How often it is paid: `month`, or `quarter` for a debt that is not a card. */
            'interval' => ['required', Rule::enum(PaymentInterval::class)->only([PaymentInterval::Month, PaymentInterval::Quarter])],
            /** The month of a payment as `YYYY-MM`, from which the later ones are counted, not before `from`. To keep the months of a quarterly payment, give the one already due next (`next_due` of the debt). */
            'due_from' => ['required', ...PersonalRules::month()],
            /** In minor units of the debt's currency: the new purchases expected on the card each month. Required for a card, where 0 means that the forecast is counted without new purchases. Any other debt has none. */
            'purchases_minor' => [Rule::requiredIf($this->isForCard()), ...PersonalRules::amount()],
            /** Whether every plan that starts later goes too, so that this one applies from then on. Default false, which keeps them. */
            'replace_later' => ['sometimes', 'required', 'boolean'],
        ];
    }
}
