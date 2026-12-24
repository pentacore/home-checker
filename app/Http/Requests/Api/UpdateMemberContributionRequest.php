<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\ContributionKind;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateMemberContributionRequest extends FormRequest
{
    public function kind(): ContributionKind
    {
        return ContributionKind::from($this->string('kind')->toString());
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isFixed = $this->input('kind') === ContributionKind::Fixed->value;
        $isShare = $this->input('kind') === ContributionKind::Share->value;

        return [
            /** How the member contributes from the month on: `share` takes part in the split of every shared cost, `fixed` pays a set amount a month, `none` does not contribute. */
            'kind' => ['required', Rule::enum(ContributionKind::class)],
            /** The amount a month in minor units of the household's base currency: required for `fixed`, and not allowed otherwise. */
            'amount_minor' => [Rule::requiredIf($isFixed), Rule::prohibitedIf(! $isFixed), 'integer', 'min:1', 'max:1000000000000'],
            /** The member's monthly income from the same month, in minor units of the household's base currency, added together with the contribution. Only with `share`, and only when the member has no income from that date. */
            'income_minor' => ['sometimes', Rule::prohibitedIf(! $isShare), 'integer', 'min:0', 'max:1000000000000'],
        ];
    }
}
