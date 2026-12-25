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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** `none` shares nothing. `picked` shares the payments that have `shared` on and the payments of the debts that have, as they are planned, and nothing else. `all` shares the whole page: the months, the pay, the household's part, every payment, every debt with what is owed and every comment and note. */
            'level' => ['required', 'string', Rule::in(['none', 'picked', 'all'])],
        ];
    }
}
