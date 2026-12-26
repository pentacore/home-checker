<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use App\Money\Money;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use SensitiveParameter;

final class UpdatePersonalDebtPaidRequest extends FormRequest
{
    /**
     * Only the fields that were sent, as the month editor takes them.
     *
     * @param  string  $currency  that of the debt
     * @return array{amount: Money|null, note?: string|null}
     */
    public function changes(#[SensitiveParameter] string $currency): array
    {
        return [
            'amount' => $this->input('amount_minor') === null ? null : Money::of($this->integer('amount_minor'), $currency),
            ...($this->has('note') ? ['note' => $this->filled('note') ? $this->string('note')->toString() : null] : []),
        ];
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** What was really paid, in minor units of the debt's currency; 0 when nothing was. Null takes it away, so that the plan counts again, and an extra payment without a note goes. */
            'amount_minor' => ['present', 'nullable', ...PersonalRules::amount()],
            /** The caller's own note on the debt's line, for this month only. Null takes it away. Left out, it stays as it is. */
            'note' => ['sometimes', ...PersonalRules::comment()],
        ];
    }
}
