<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Costs\MonthKey;
use App\Http\Rules\PersonalRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdatePersonalPaymentRequest extends FormRequest
{
    /**
     * Only the fields that were sent, as the payment editor takes them.
     *
     * @return array{name?: string, comment?: string|null, shared?: bool, last_month?: CarbonImmutable|null}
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

        if ($this->has('last_month')) {
            $changes['last_month'] = $this->filled('last_month') ? MonthKey::parse($this->string('last_month')->toString()) : null;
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
            /** Whether those the caller shares picked payments with see this one; refused as true for money in. Send it only to change it. */
            'shared' => ['sometimes', 'required', 'boolean'],
            /** The last month a payment can fall due, as `YYYY-MM`, not before the first; null takes the end away. */
            'last_month' => ['sometimes', 'nullable', ...PersonalRules::month()],
        ];
    }
}
