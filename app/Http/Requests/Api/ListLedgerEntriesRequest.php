<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\PageCursor;
use App\Ledger\EntryKind;
use App\Ledger\Party;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ListLedgerEntriesRequest extends FormRequest
{
    /**
     * The filters of the listing, as the entry query takes them.
     *
     * @return array{kind?: EntryKind, party?: Party, with?: Party, from?: string, to?: string}
     */
    public function filters(): array
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return self::filtersOf($validated);
    }

    /**
     * The filters of the listing from query parameters that passed `rules()`, as the entry query takes them. The ledger
     * page reads its own query through this, so it asks for exactly what the API accepts.
     *
     * @param  array<string, mixed>  $validated
     * @return array{kind?: EntryKind, party?: Party, with?: Party, from?: string, to?: string}
     */
    public static function filtersOf(array $validated): array
    {
        return [
            ...(is_string($validated['kind'] ?? null) ? ['kind' => EntryKind::from($validated['kind'])] : []),
            ...(is_string($validated['party'] ?? null) ? ['party' => Party::fromKey($validated['party'])] : []),
            ...(is_string($validated['with'] ?? null) ? ['with' => Party::fromKey($validated['with'])] : []),
            ...(is_string($validated['from'] ?? null) ? ['from' => $validated['from']] : []),
            ...(is_string($validated['to'] ?? null) ? ['to' => $validated['to']] : []),
        ];
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * Only this kind of entry: `expense`, `debt` or `payment`.
             *
             * @query
             */
            'kind' => ['sometimes', Rule::enum(EntryKind::class)],
            /**
             * Only the entries this party paid or holds a share of, a member or contact of the household as `member:3` or `contact:2`.
             *
             * @query
             */
            'party' => ['required_with:with', 'string', 'regex:/^(?:member|contact):[1-9]\d{0,17}$/D'],
            /**
             * A second party, as `party`: only the entries between the two, in which one paid and the other holds a share, each with a `pair_effect`: what it added to what this party owes `party` in the base currency (below zero: to what `party` owes this party). The effects of all the entries add up to the balance of the pair. Needs `party`.
             *
             * @query
             */
            'with' => ['sometimes', 'string', 'different:party', 'regex:/^(?:member|contact):[1-9]\d{0,17}$/D'],
            /**
             * Only entries from this day, `Y-m-d`, 2000-01-01 or later.
             *
             * @query
             */
            'from' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            /**
             * Only entries up to and including this day, `Y-m-d`, 2000-01-01 or later.
             *
             * @query
             */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'after_or_equal:from'],
            /**
             * The `next_cursor` of the previous page.
             *
             * @query
             */
            'cursor' => ['sometimes', 'string', 'max:2048', PageCursor::byDate('occurred_on')],
        ];
    }
}
