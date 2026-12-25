<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthIsClosed;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and removes the lines of an open month, one change at a time under the month's row lock, and keeps
 * what each line counts, its conversion and its part from savings in step. A closed month answers `MonthIsClosed`,
 * whichever request got there first. Only the category of a one-off line can change there, since it is no figure.
 *
 * A change that would leave a line with more from savings than it costs is refused with a validation error on
 * `from_savings_minor`, and nothing is written. When a rate cannot be had the line stays unconverted and the month usable:
 * closing it is what insists, and checks the savings of such a line then.
 *
 * Converting may ask the rate source over the network while the lock is held; the month is the household's own, so
 * only its members wait.
 */
final readonly class LineEditor
{
    public function __construct(private LineConverter $converter) {}

    /**
     * Adds a one-off line, counted at its amount from the start: planned and actual are both `amount_minor`. It is a
     * `manual` line unless a `source` says otherwise (a confirmed invoice adds an `import` line with its invoice).
     *
     * @param  array{name: string, cost_group_id?: int|null, currency: string, amount_minor: int, split_rule: SplitRule, occurred_on?: string|null, from_savings_minor?: int|null, note?: string|null, source?: LineSource, invoice_import_id?: int|null, category_id?: int|null}  $data
     *
     * @throws MonthIsClosed
     * @throws ValidationException when the savings are above the cost
     */
    public function add(CostMonth $month, array $data): CostMonthLine
    {
        return DB::transaction(function () use ($month, $data): CostMonthLine {
            $locked = MonthLock::open($month);
            $groupId = $data['cost_group_id'] ?? null;
            $groupName = $groupId === null ? HouseholdDefaults::FALLBACK_GROUP : $locked->household->costGroups()->findOrFail($groupId)->name;
            $line = new CostMonthLine([
                'cost_item_id' => null,
                'source' => $data['source'] ?? LineSource::Manual,
                'invoice_import_id' => $data['invoice_import_id'] ?? null,
                'item_name' => $data['name'],
                'group_name' => $groupName,
                'split_rule' => $data['split_rule'],
                'currency' => $data['currency'],
                'planned_minor' => $data['amount_minor'],
                'actual_minor' => $data['amount_minor'],
                'occurred_on' => ($data['occurred_on'] ?? null) === null ? $locked->month : CarbonImmutable::parse($data['occurred_on']),
                'rate_overridden' => false,
                'from_savings_minor' => $data['from_savings_minor'] ?? 0,
                'note' => $data['note'] ?? null,
                'category_id' => $data['category_id'] ?? null,
                'sort_order' => ((int) $locked->lines()->max('sort_order')) + 1,
            ]);
            $line->setRelation('month', $locked);

            $this->converter->convert($line);
            $this->assertSavingsWithinCost($line);

            $locked->lines()->save($line);

            return $line;
        });
    }

    /**
     * Changes the fields that are given. An `actual_minor` of null returns the line to its planned amount; a `rate` of
     * null gives it back to the day's rate. `name`, `split_rule` and `category_id` belong to a one-off line only: the request
     * refuses them for any other. A `category_id` alone is taken in a closed month too.
     *
     * An `actual_minor` in the changes is a person's amount (or an invoice's) and takes the line's mark as the bank's amount
     * away, even when it is the same figure; only the mortgage code passes `actual_from_mortgage` as true with it.
     *
     * @param  array{actual_minor?: int|null, actual_from_mortgage?: bool, occurred_on?: string, rate?: string|null, from_savings_minor?: int, note?: string|null, name?: string, split_rule?: SplitRule, invoice_import_id?: int|null, category_id?: int|null}  $changes
     *
     * @throws MonthIsClosed
     * @throws ValidationException when a rate is given for a line in the base currency, or the savings are above the cost
     */
    public function update(CostMonthLine $line, array $changes): CostMonthLine
    {
        if (array_key_exists('category_id', $changes) && count($changes) === 1) {
            return $this->categorise($line, $changes['category_id']);
        }

        return DB::transaction(function () use ($line, $changes): CostMonthLine {
            $locked = MonthLock::open($line->month);
            // The line as it is now, not as the request found it.
            $current = $locked->lines()->whereKey($line->id)->lockForUpdate()->firstOrFail();

            $current->fill(array_intersect_key($changes, array_flip(['actual_minor', 'from_savings_minor', 'note', 'split_rule', 'invoice_import_id', 'category_id'])));

            if (array_key_exists('actual_minor', $changes)) {
                if (($changes['actual_from_mortgage'] ?? false) === true && $changes['actual_minor'] !== null) {
                    $current->setActualFromMortgage($changes['actual_minor']);
                } else {
                    $current->actual_from_mortgage = false;
                }
            }

            if (array_key_exists('name', $changes)) {
                $current->item_name = $changes['name'];
            }

            if (array_key_exists('occurred_on', $changes)) {
                $current->occurred_on = CarbonImmutable::parse($changes['occurred_on']);
            }

            $baseCurrency = $locked->household->base_currency;

            if (isset($changes['rate']) && $current->currency === $baseCurrency) {
                throw ValidationException::withMessages(['rate' => __('A rate is only for a cost in another currency than :currency.', ['currency' => $baseCurrency])]);
            }

            if (array_key_exists('rate', $changes)) {
                $this->converter->withRate($current, $changes['rate']);
            } elseif ($current->isDirty(['actual_minor', 'occurred_on']) || $current->base_minor === null) {
                $this->converter->convert($current);
            }

            $this->assertSavingsWithinCost($current);

            $current->save();

            return $current;
        });
    }

    /**
     * Removes a one-off line. A line from the rules, the import of the sheet or an imported invoice is never deleted: it
     * is corrected through its actual amount.
     *
     * @throws MonthIsClosed
     * @throws ValidationException when the line is not a one-off line
     */
    public function remove(CostMonthLine $line): void
    {
        DB::transaction(function () use ($line): void {
            $locked = MonthLock::open($line->month);
            $current = $locked->lines()->whereKey($line->id)->lockForUpdate()->firstOrFail();

            if ($current->source !== LineSource::Manual) {
                throw ValidationException::withMessages(['line' => __('Only a one-off line can be deleted. Correct a line from the rules through its actual amount.')]);
            }

            $current->delete();
        });
    }

    /**
     * Sets the category alone: nothing is converted or checked, since no figure of the line or the month changes.
     *
     * @throws MonthIsClosed when the month is closed and the line is of a cost
     */
    private function categorise(CostMonthLine $line, ?int $categoryId): CostMonthLine
    {
        return DB::transaction(function () use ($line, $categoryId): CostMonthLine {
            $locked = MonthLock::acquire($line->month);
            $current = $locked->lines()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            throw_if($locked->status !== MonthStatus::Open && $current->cost_item_id !== null, MonthIsClosed::for($locked->month));

            $current->update(['category_id' => $categoryId]);

            return $current;
        });
    }

    /**
     * @throws ValidationException
     */
    private function assertSavingsWithinCost(CostMonthLine $line): void
    {
        if ($line->base_minor !== null && $line->from_savings_minor > $line->base_minor) {
            throw ValidationException::withMessages(['from_savings_minor' => __('The part paid from savings cannot be above the cost of the line.')]);
        }
    }
}
