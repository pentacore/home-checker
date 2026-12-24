<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\PageCursor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ListMyLedgerEntriesRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The `next_cursor` of the previous page.
             *
             * @query
             */
            'cursor' => ['sometimes', 'string', 'max:2048', PageCursor::byDate('occurred_on')],
        ];
    }
}
