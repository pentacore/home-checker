<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\KnownCurrency;
use App\Http\Rules\UsableCategory;
use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLedgerEntryRequest extends FormRequest
{
    /**
     * The entry to write, as the entry recorder takes it.
     *
     * @return array{kind: EntryKind, occurred_on: string, description: string, payer: Party, total_minor: int, currency: string, rate: string|null, split: SplitMode, parts: list<array{party: Party, amount_minor?: int, percent?: string}>, category_id?: int|null}
     */
    public function entry(): array
    {
        // The `integer` rule also accepts a numeric string such as "5" and a whole float such as 5.0, and the limits of the
        // rules keep every one of them far below PHP_INT_MAX, so the cast is exact. The recorder takes integers only.
        /** @var array{kind: string, occurred_on: string, description: string, payer: array{type: string, id: int|string|float}, total_minor: int|string|float, currency: string, rate?: string|int|float|null, split?: string|null, parts: list<array{party: array{type: string, id: int|string|float}, amount_minor?: int|string|float, percent?: string|int|float}>, category_id?: int|string|null} $validated */
        $validated = $this->validated();

        $parts = [];

        foreach ($validated['parts'] as $part) {
            $parts[] = [
                'party' => $this->party($part['party']),
                ...(isset($part['amount_minor']) ? ['amount_minor' => (int) $part['amount_minor']] : []),
                ...(isset($part['percent']) ? ['percent' => (string) $part['percent']] : []),
            ];
        }

        return [
            'kind' => EntryKind::from($validated['kind']),
            'occurred_on' => $validated['occurred_on'],
            'description' => $validated['description'],
            'payer' => $this->party($validated['payer']),
            'total_minor' => (int) $validated['total_minor'],
            'currency' => $validated['currency'],
            'rate' => isset($validated['rate']) ? (string) $validated['rate'] : null,
            // A debt or a payment has one holder of the whole total, whatever the split says.
            'split' => SplitMode::tryFrom($validated['split'] ?? '') ?? SplitMode::Equal,
            'parts' => $parts,
            // Left out it is not touched, though everything else is sent again.
            ...(array_key_exists('category_id', $validated) ? ['category_id' => $validated['category_id'] === null ? null : (int) $validated['category_id']] : []),
        ];
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isExpense = fn (): bool => $this->input('kind') === EntryKind::Expense->value;

        return [
            /** What the entry is: `expense` (split between the parties in `parts`), `debt` (an IOU: the one party in `parts` owes the payer the whole total) or `payment` (money handed over to settle a debt; the one party in `parts` receives it). */
            'kind' => ['required', Rule::enum(EntryKind::class)],
            /** The day it happened, `Y-m-d`, from 2000-01-01 to a year from today. It decides the exchange rate when the currency is not the base currency. */
            'occurred_on' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', $this->notMoreThanAYearAhead(...)],
            /** What it was for, for example `Dinner`. */
            'description' => ['required', 'string', 'min:1', 'max:255'],
            /** What the money went to, a category of this household that is not removed, or the one the entry has already. Any kind of entry may have one; only an expense uses it. Left out, an entry that is changed keeps the one it has; null takes it away. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), $this->currentCategoryId())],
            /** Who paid, a member or contact of the household as `{type, id}`; see the ledger parties. */
            'payer' => ['required', 'array:type,id'],
            'payer.type' => ['required', 'string', Rule::enum(PartyType::class)],
            'payer.id' => ['required', 'integer', 'min:1', 'max:999999999999999999'],
            /** The total in minor units (öre, cent) of `currency`, from 1 to 99 999 999 999, and no more than that either once converted to the base currency. */
            'total_minor' => ['required', 'integer', 'min:1', 'max:'.LedgerEntry::MAX_MINOR],
            /** The ISO 4217 currency code in capitals the total was paid in. */
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D', new KnownCurrency],
            /** Units of the base currency per unit of `currency`, typed by hand as a decimal string above zero: the entry keeps it and is marked as having a rate by hand. Left out, the rate of `occurred_on` is used. Not allowed for an amount in the base currency. */
            'rate' => ['sometimes', 'nullable', 'regex:/^(?!0+(?:\.0+)?$)\d{1,10}(?:\.\d{1,8})?$/D'],
            /** How an expense is divided: `equal` (evenly, the remainder to the earlier parties), `amounts` (by `amount_minor` of each part, which must add up to the total) or `percentages` (by `percent` of each part, which must add up to exactly 100). Required for an expense and ignored for a debt or payment. */
            'split' => [Rule::requiredIf($isExpense), 'nullable', Rule::enum(SplitMode::class)],
            /** Who the entry is for: 1 to 50 parts. An expense is shared between them (the payer may be one of them: their own part), a debt or payment names exactly one other party. */
            'parts' => ['required', 'array', 'min:1', 'max:50'],
            /** The member or contact of the household the part is for, as `{type, id}`. */
            'parts.*.party' => ['required', 'array:type,id'],
            'parts.*.party.type' => ['required', 'string', Rule::enum(PartyType::class)],
            'parts.*.party.id' => ['required', 'integer', 'min:1', 'max:999999999999999999'],
            /** The part in minor units of `currency`, for the split `amounts`. */
            'parts.*.amount_minor' => ['sometimes', 'integer', 'min:0', 'max:'.LedgerEntry::MAX_MINOR],
            /** The part as a percentage, for the split `percentages`, such as `33.33`: a decimal string above zero. */
            'parts.*.percent' => ['sometimes', 'regex:/^\d{1,3}(?:\.\d{1,6})?$/D'],
        ];
    }

    /**
     * The category the entry has now, when one is changed; null for a new one. Not in `rules()`, where Typefinder warns of
     * the branch (https://github.com/pentacore/Laravel-Typefinder/issues/426).
     */
    protected function currentCategoryId(): ?int
    {
        $entry = $this->route('entry');

        return $entry instanceof LedgerEntry ? $entry->category_id : null;
    }

    /**
     * A day no later than a year from today.
     *
     * @param  Closure(string, string|null=): mixed  $fail
     */
    private function notMoreThanAYearAhead(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && $value > now()->addYear()->toDateString()) {
            $fail(__('The day must be no later than a year from today.'));
        }
    }

    /**
     * @param  array{type: string, id: int|string|float}  $party
     */
    private function party(array $party): Party
    {
        return Party::of(PartyType::from($party['type']), (int) $party['id']);
    }
}
