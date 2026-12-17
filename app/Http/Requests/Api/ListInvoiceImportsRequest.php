<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\PageCursor;
use App\Invoices\InvoiceImportStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListInvoiceImportsRequest extends FormRequest
{
    /**
     * The status to list, or null for the default list.
     */
    public function status(): ?InvoiceImportStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? InvoiceImportStatus::from($status) : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * Only imports in this status: `queued`, `extracted`, `failed`, `confirmed` or `discarded`. Without it every status except `discarded` is listed.
             *
             * @query
             */
            'status' => ['sometimes', Rule::enum(InvoiceImportStatus::class)],
            /**
             * The `next_cursor` of the previous page.
             *
             * @query
             */
            'cursor' => ['sometimes', 'string', 'max:2048', PageCursor::byTime('created_at')],
        ];
    }
}
