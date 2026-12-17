<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateMonthRequest extends FormRequest
{
    /**
     * Only the fields that were sent, as the month editor takes them.
     *
     * @return array{transfer_override?: array{amount_minor: int, reason: string}|null, transfer_received?: bool}
     */
    public function changes(): array
    {
        $changes = [];

        if ($this->has('transfer_override')) {
            /** @var array{amount_minor: int, reason: string}|null $override */
            $override = $this->validated('transfer_override');
            $changes['transfer_override'] = $override === null ? null : ['amount_minor' => (int) $override['amount_minor'], 'reason' => $override['reason']];
        }

        if ($this->has('transfer_received')) {
            $changes['transfer_received'] = $this->boolean('transfer_received');
        }

        return $changes;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $hasOverride = fn (): bool => is_array($this->input('transfer_override'));

        return [
            /** The transfer the partner makes instead of the calculated one, with the reason; null takes an override away. Only while the month is open, and never above the month's shared amount. */
            'transfer_override' => ['sometimes', 'nullable', 'array:amount_minor,reason'],
            /** The transfer in minor units of the base currency, from 0 to the shared amount of the month. */
            'transfer_override.amount_minor' => [Rule::requiredIf($hasOverride), 'integer', 'min:0', 'max:1000000000000'],
            /** Why the transfer is set by hand: required, and not blank. */
            'transfer_override.reason' => [Rule::requiredIf($hasOverride), 'string', 'regex:/\S/u', 'max:1000'],
            /** Marks the partner's transfer as received (true, now) or not received (false); allowed on a closed month too. */
            'transfer_received' => ['sometimes', 'boolean'],
        ];
    }
}
