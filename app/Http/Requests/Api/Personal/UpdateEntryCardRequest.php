<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateEntryCardRequest extends FormRequest
{
    /**
     * The card that paid; null for none.
     */
    public function cardId(): ?string
    {
        return $this->filled('debt_id') ? $this->string('debt_id')->toString() : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The id of the card, one of the caller's own debts of the kind `card` that is in use in the month of the entry; null for an account or cash. */
            'debt_id' => ['present', 'nullable', 'uuid'],
        ];
    }
}
