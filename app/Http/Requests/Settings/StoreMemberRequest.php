<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Costs\ContributionKind;
use App\Costs\MonthKey;
use App\Households\MemberRole;
use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Override;

/**
 * A new member with what they contribute from a month on. The amounts are in minor units of the household's currency, as
 * the API takes them.
 */
final class StoreMemberRequest extends FormRequest
{
    use ProfileValidationRules;

    #[Override]
    protected $redirectRoute = 'member-settings.index';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isFixed = $this->input('kind') === ContributionKind::Fixed->value;
        $isShare = $this->input('kind') === ContributionKind::Share->value;

        return [
            ...$this->profileRules(),
            'locale' => ['required', 'string', Rule::in(SetLocale::SUPPORTED)],
            'role' => ['required', Rule::enum(MemberRole::class)],
            'kind' => ['required', Rule::enum(ContributionKind::class)],
            'month' => ['required', 'string', 'regex:'.MonthKey::PATTERN],
            'amount_minor' => [Rule::requiredIf($isFixed), Rule::prohibitedIf(! $isFixed), 'nullable', 'integer', 'min:1', 'max:1000000000000'],
            // Whether an income is needed is decided with the change, under the household's lock.
            'income_minor' => [Rule::prohibitedIf(! $isShare), 'nullable', 'integer', 'min:0', 'max:1000000000000'],
        ];
    }
}
