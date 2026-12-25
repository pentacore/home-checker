<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdatePersonalDebtRequest extends FormRequest
{
    /**
     * Only the fields that were sent, as the debt editor takes them.
     *
     * @return array{name?: string, comment?: string|null, shared?: bool, ended_from?: CarbonImmutable|null}
     */
    public function changes(): array
    {
        $changes = [];

        if ($this->has('name')) {
            $changes['name'] = $this->string('name')->toString();
        }

        if ($this->has('comment')) {
            $changes['comment'] = $this->filled('comment') ? $this->string('comment')->toString() : null;
        }

        if ($this->has('shared')) {
            $changes['shared'] = $this->boolean('shared');
        }

        if ($this->has('ended_from')) {
            $changes['ended_from'] = $this->filled('ended_from') ? MonthKey::parse($this->string('ended_from')->toString()) : null;
        }

        return $changes;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The new name. */
            'name' => ['sometimes', 'required', ...PersonalRules::name()],
            /** The comment; null takes it away. */
            'comment' => ['sometimes', ...PersonalRules::comment()],
            /** Whether those the caller shares picked payments with see the payment of this debt, without the balance: the last payment is what was left, and with straight amortisation the amounts tell roughly what is owed. Refused as true for a card. Send it only to change it. */
            'shared' => ['sometimes', 'required', 'boolean'],
            /** For a card only: the first month it is no longer used, as `YYYY-MM`, when nothing is owed on it by then; null takes the card up again. */
            'ended_from' => ['sometimes', 'nullable', ...PersonalRules::month()],
        ];
    }
}
