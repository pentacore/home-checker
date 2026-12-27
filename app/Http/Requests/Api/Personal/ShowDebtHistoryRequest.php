<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ShowDebtHistoryRequest extends FormRequest
{
    /**
     * The loan to tell of by itself, in small letters; null for the whole debt.
     */
    public function loanId(): ?string
    {
        return $this->has('loan') ? $this->string('loan')->lower()->toString() : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The id of one of the loans of a collected debt, to have its history by itself; the whole debt when left out.
             *
             * @query
             */
            'loan' => ['sometimes', 'uuid'],
        ];
    }
}
