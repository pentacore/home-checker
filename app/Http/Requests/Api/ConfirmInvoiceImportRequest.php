<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\LineConverter;
use App\Costs\MonthKey;
use App\Costs\SplitRule;
use App\Http\Rules\KnownCurrency;
use App\Invoices\ConfirmDecision;
use App\Invoices\ExtractedInvoice;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Pentacore\Typefinder\Attributes\TypefinderOverrides;

// What `target` needs depends on its type, so its other fields are typed as optional, which is right. Typefinder warns of the
// branches until a field is declared; `month` is declared as it is typed anyway.
#[TypefinderOverrides(['month' => 'string'])]
final class ConfirmInvoiceImportRequest extends FormRequest
{
    /** The kinds of target an invoice can be put on. */
    private const array TARGETS = ['line', 'item', 'new_item', 'one_off'];

    /**
     * What the person decided, as the confirmer takes it. An amount or currency that was left out stays null: the
     * confirmer fills it in from the import it has locked, and refuses when that has none. Whole numbers that arrived as numeric strings are cast here,
     * after validation, so nothing downstream sees a string where it expects an int.
     */
    public function decision(): ConfirmDecision
    {
        /** @var array{month: string, amount_minor?: int|string|null, currency?: string|null, occurred_on?: string|null, target: array{type: 'line'|'item'|'new_item'|'one_off', line_id?: int|string, item_id?: int|string, name?: string, cost_group_id?: int|string|null, split_rule?: string}} $validated */
        $validated = $this->validated();
        $target = $validated['target'];
        $occurredOn = $validated['occurred_on'] ?? null;

        return new ConfirmDecision(
            month: MonthKey::parse($validated['month']),
            amountMinor: ($validated['amount_minor'] ?? null) === null ? null : (int) $validated['amount_minor'],
            currency: $validated['currency'] ?? null,
            target: $target['type'],
            occurredOn: $occurredOn === null ? null : (CarbonImmutable::createFromFormat('!Y-m-d', $occurredOn) ?: null),
            lineId: isset($target['line_id']) ? (int) $target['line_id'] : null,
            itemId: isset($target['item_id']) ? (int) $target['item_id'] : null,
            name: $target['name'] ?? null,
            costGroupId: isset($target['cost_group_id']) ? (int) $target['cost_group_id'] : null,
            splitRule: isset($target['split_rule']) ? SplitRule::from($target['split_rule']) : null,
            reopen: $this->boolean('reopen'),
            closeAgain: $this->boolean('close_again'),
            allowDuplicate: $this->boolean('allow_duplicate'),
            rememberSupplier: $this->boolean('remember_supplier', true),
        );
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $householdId = $this->user()?->household_id;
        $type = $this->input('target.type');
        $type = is_string($type) ? $type : '';

        $group = Rule::exists('cost_groups', 'id')->where('household_id', $householdId);

        return [
            /** The month the amount is booked in, `YYYY-MM`. A month that is not opened is opened for it (it must have begun); a closed month is refused unless `reopen` is true. */
            'month' => ['required', 'string', 'regex:'.MonthKey::PATTERN],
            /** The amount in minor units (öre, cent) of `currency`, from 0 to 1 000 000 000 000: what the line will count, which may differ from what the AI read. Left out, the total the AI read is used; a credit note has no such total, so it needs this. */
            'amount_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.LineConverter::MAX_BASE_MINOR],
            /** The ISO 4217 currency code in capitals of the amount. Left out, the currency of the total the AI read. */
            'currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/D', new KnownCurrency],
            /** The day the cost was incurred, `Y-m-d`, within the month; it decides the exchange rate when the currency is not that of the line. Left out, a line keeps its day and a new one gets the first of the month. */
            'occurred_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', $this->withinMonth(...)],
            /** Where the amount goes: exactly one of `{type: "line", line_id}` (a line of that month), `{type: "item", item_id}` (the line of a cost that is in force that month), `{type: "new_item", name, cost_group_id, split_rule}` (a new cost, valid from that month, with this amount) or `{type: "one_off", name, cost_group_id?, split_rule}` (a line with no cost behind it). */
            'target' => ['required', 'array:'.match ($type) {
                'line' => 'type,line_id',
                'item' => 'type,item_id',
                'new_item' => 'type,name,cost_group_id,split_rule',
                'one_off' => 'type,name,cost_group_id,split_rule',
                default => 'type',
            }],
            /** `line`, `item`, `new_item` or `one_off`. */
            'target.type' => ['required', 'string', Rule::in(self::TARGETS)],
            /** For `line`: the id of a line of the month. */
            'target.line_id' => [Rule::requiredIf($type === 'line'), 'integer', 'min:1', 'max:999999999999999999'],
            /** For `item`: the id of a cost of the household that is in force in the month. */
            'target.item_id' => [
                Rule::requiredIf($type === 'item'),
                'integer',
                'min:1',
                'max:999999999999999999',
                Rule::exists('cost_items', 'id')->where('household_id', $householdId),
            ],
            /** For `new_item` and `one_off`: the name of the cost or line. A new cost's name is unique in the household. */
            'target.name' => [
                Rule::requiredIf(in_array($type, ['new_item', 'one_off'], true)),
                'string',
                'max:255',
                ...($type === 'new_item' ? [Rule::unique('cost_items', 'name')->where('household_id', $householdId)] : []),
            ],
            /** For `new_item` (required) and `one_off` (optional, `Övrigt` when left out): a group of the household. */
            'target.cost_group_id' => [
                Rule::requiredIf($type === 'new_item'),
                'nullable',
                'integer',
                'min:1',
                'max:999999999999999999',
                $group,
            ],
            /** For `new_item` and `one_off`: how the cost is split, `income_share` or `equal`. */
            'target.split_rule' => [Rule::requiredIf(in_array($type, ['new_item', 'one_off'], true)), 'string', Rule::enum(SplitRule::class)],
            /** Reopen the month first when it is closed (the reopening is recorded in the audit trail with this invoice). Default false: a closed month is refused with 409. */
            'reopen' => ['sometimes', 'boolean'],
            /** Close the month again afterwards, when `reopen` reopened it. Default false: it stays open. */
            'close_again' => ['sometimes', 'boolean'],
            /** Book the invoice even when it repeats one that was confirmed (same supplier, invoice number and period). Default false: refused with 409. */
            'allow_duplicate' => ['sometimes', 'boolean'],
            /** Remember that this supplier's invoices go to the cost of the target, so the next one is suggested it. Default true; nothing is remembered for a one-off line. */
            'remember_supplier' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Early, friendly checks against the import the route found: what the AI read and the person left out must still be
     * there, an amount to use in a currency to use. The confirmer makes the same checks again on the import it has locked,
     * and is the authority: an import that was still `queued` here may have been read since.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $import = $this->route('import');

            // An import that is not waiting for review is the confirmer's 409, whatever the body says about amounts.
            if ($validator->errors()->isNotEmpty() || ($import instanceof InvoiceImport && $import->status !== InvoiceImportStatus::Extracted)) {
                return;
            }

            $invoice = $this->extracted();
            $total = $invoice?->total;

            if ($this->input('amount_minor') === null) {
                if ($invoice?->documentType === 'credit_note') {
                    $validator->errors()->add('amount_minor', __('A credit note has no amount to put on a line. Enter the amount the line should count.'));
                } elseif (! $total instanceof Money) {
                    $validator->errors()->add('amount_minor', __('The AI read no total from this invoice. Enter the amount.'));
                } elseif ($this->filled('currency') && $this->input('currency') !== $total->currency) {
                    $validator->errors()->add('currency', __('The total the AI read is in :currency. To use another currency, enter the amount too.', ['currency' => $total->currency]));
                }

                return;
            }

            if (! $this->filled('currency') && ! $total instanceof Money) {
                $validator->errors()->add('currency', __('The AI read no currency from this invoice. Enter the currency.'));
            }
        }];
    }

    /**
     * What the AI read from the import of the route, when it has read anything.
     */
    private function extracted(): ?ExtractedInvoice
    {
        $import = $this->route('import');

        return $import instanceof InvoiceImport ? $import->extractedInvoice() : null;
    }

    /**
     * A day of the month the amount is booked in.
     *
     * @param  Closure(string, string|null=): mixed  $fail
     */
    private function withinMonth(string $attribute, mixed $value, Closure $fail): void
    {
        $month = $this->input('month');

        if (! is_string($value) || ! is_string($month) || ! str_starts_with($value, $month.'-')) {
            $fail(__('The day must be within the month :month.', ['month' => is_string($month) ? $month : '']));
        }
    }
}
