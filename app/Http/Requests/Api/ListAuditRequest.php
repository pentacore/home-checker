<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Audit\AuditChannel;
use App\Http\Rules\PageCursor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListAuditRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * Only changes to this kind of record, such as `household` or `member_income`.
             *
             * @query
             */
            'auditable_type' => ['sometimes', 'string', 'regex:/^[a-z][a-z_]{0,63}$/D'],
            /**
             * Only changes to the record with this id; usually sent together with `auditable_type`.
             *
             * @query
             */
            'auditable_id' => ['sometimes', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
            /**
             * Only changes that came in through this channel.
             *
             * @query
             */
            'channel' => ['sometimes', Rule::enum(AuditChannel::class)],
            /**
             * Only changes made on or after this day, `Y-m-d`, 2000-01-01 or later.
             *
             * @query
             */
            'from' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            /**
             * Only changes made on or before this day, `Y-m-d`, 2000-01-01 or later.
             *
             * @query
             */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'after_or_equal:from'],
            /**
             * The `next_cursor` of the previous page.
             *
             * @query
             */
            'cursor' => ['sometimes', 'string', 'max:2048', PageCursor::byTime('created_at')],
        ];
    }
}
