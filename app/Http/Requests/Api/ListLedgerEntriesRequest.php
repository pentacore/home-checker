<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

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
        /** @var array{kind?: string, party?: string, with?: string, from?: string, to?: string} $validated */
        $validated = $this->validated();

        return [
            ...(isset($validated['kind']) ? ['kind' => EntryKind::from($validated['kind'])] : []),
            ...(isset($validated['party']) ? ['party' => Party::fromKey($validated['party'])] : []),
            ...(isset($validated['with']) ? ['with' => Party::fromKey($validated['with'])] : []),
            ...(isset($validated['from']) ? ['from' => $validated['from']] : []),
            ...(isset($validated['to']) ? ['to' => $validated['to']] : []),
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
             * Only entries from this day, `Y-m-d`.
             *
             * @query
             */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /**
             * Only entries up to and including this day, `Y-m-d`.
             *
             * @query
             */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            /**
             * The `next_cursor` of the previous page.
             *
             * @query
             */
            'cursor' => ['sometimes', 'string', 'max:2048'],
        ];
    }
}
