<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StorePersonalDebtPaymentRequest extends FormRequest
{
    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->toString() : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The id of one of the caller's own debts, which has no line in the month. */
            'debt_id' => ['required', 'uuid'],
            /** What was paid, in minor units of the debt's currency. */
            'amount_minor' => ['required', ...PersonalRules::amount()],
            /** A note on the line. */
            'note' => ['sometimes', ...PersonalRules::comment()],
        ];
    }
}
