<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Personal\ShareLevel;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdatePersonalShareRequest extends FormRequest
{
    /**
     * How much to share; null for nothing. Only when `isAnswerAlone()` is false.
     */
    public function level(): ?ShareLevel
    {
        return ShareLevel::tryFrom($this->string('level')->toString());
    }

    /**
     * Whether only the answer about the expenses was sent, so that how much is shared stays as it is.
     */
    public function isAnswerAlone(): bool
    {
        return $this->missing('level');
    }

    /**
     * The answer about the expenses; null when none was sent.
     */
    public function includesExpenses(): ?bool
    {
        return $this->has('includes_expenses') ? $this->boolean('includes_expenses') : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** `none` shares nothing. `picked` shares the payments that have `shared` on and the payments of the debts that have, as they are planned, and nothing else. `all` shares the whole page: the months, the pay, the household's part, every payment, every debt with what is owed and every comment and note, and with `includes_expenses` true the expenses, the overview and which card paid. Left out, only `includes_expenses` is changed. */
            'level' => ['required_without:includes_expenses', 'string', Rule::in(['none', 'picked', 'all'])],
            /** Only with `all`, or alone for a member who sees the whole page already, which then stays as it is: whether the whole page includes the caller's expenses, their overview per category and which card paid. Left out, it stays as it was answered for a member who sees the whole page already, and is unanswered for one who did not: nothing of it is shown then, and the caller is asked. */
            'includes_expenses' => ['sometimes', 'required', 'prohibited_if:level,none,picked', 'boolean'],
        ];
    }
}
