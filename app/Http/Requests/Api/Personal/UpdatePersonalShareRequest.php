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
     * How much to share; null for nothing.
     */
    public function level(): ?ShareLevel
    {
        return ShareLevel::tryFrom($this->string('level')->toString());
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
            /** `none` shares nothing. `picked` shares the payments that have `shared` on and the payments of the debts that have, as they are planned, and nothing else. `all` shares the whole page: the months, the pay, the household's part, every payment, every debt with what is owed and every comment and note, and with `includes_expenses` the expenses, the overview and which card paid. */
            'level' => ['required', 'string', Rule::in(['none', 'picked', 'all'])],
            /** Only with `all`: whether the whole page includes the caller's expenses, their overview per category and which card paid. Left out, it stays as it was answered for a member who sees the whole page already, unanswered too, and is true for one who did not. */
            'includes_expenses' => ['sometimes', 'required', 'prohibited_unless:level,all', 'boolean'],
        ];
    }
}
