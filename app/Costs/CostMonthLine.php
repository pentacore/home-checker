<?php

declare(strict_types=1);

namespace App\Costs;

use App\Audit\Audited;
use App\Categories\Category;
use App\Invoices\InvoiceImport;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\CostMonthLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One line of a stored month: what a cost is in that month, planned and, once paid, actual.
 *
 * `item_name`, `group_name` and `split_rule` are snapshots, so renaming an item never rewrites a month. The amounts are
 * in `currency`, the item's; `base_minor` is the counted amount in the household's base currency at `rate`, null while
 * the conversion is pending. Each sharer's part is frozen in `shares()` when the month closes.
 * `planned_from_mortgage` says the planned amount is what the mortgage's baseline projection had for the month and not the
 * cost's version. `actual_from_mortgage` says the actual amount is the bank's sum for the month, written by the mortgage code
 * (`setActualFromMortgage()`), not typed by a person: any other write of `actual_minor` clears it, so only such a line is
 * moved or given back to its plan when the bank's figures change.
 * `category_id` is what a one-off line goes to. A line of a cost has none: it goes by the cost's, as it is today.
 *
 * @property int $id
 * @property int $cost_month_id
 * @property int|null $cost_item_id
 * @property int|null $invoice_import_id
 * @property LineSource $source
 * @property string $item_name
 * @property string $group_name
 * @property SplitRule $split_rule
 * @property string $currency
 * @property int $planned_minor
 * @property int|null $actual_minor
 * @property bool $planned_from_mortgage
 * @property bool $actual_from_mortgage
 * @property CarbonImmutable $occurred_on
 * @property string|null $rate
 * @property CarbonImmutable|null $rate_date
 * @property bool $rate_overridden
 * @property int|null $base_minor
 * @property int $from_savings_minor
 * @property string|null $note
 * @property int $sort_order
 * @property int|null $category_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['cost_item_id', 'invoice_import_id', 'source', 'item_name', 'group_name', 'split_rule', 'currency', 'planned_minor', 'planned_from_mortgage', 'actual_from_mortgage', 'actual_minor', 'occurred_on', 'rate', 'rate_date', 'rate_overridden', 'base_minor', 'from_savings_minor', 'note', 'sort_order', 'category_id'])]
#[UseFactory(CostMonthLineFactory::class)]
class CostMonthLine extends Model
{
    use Audited;

    /** @use HasFactory<CostMonthLineFactory> */
    use HasFactory;

    /** The most characters a line's note may have; the line API refuses a longer one. */
    public const int NOTE_MAX_LENGTH = 1000;

    /** Set by `setActualFromMortgage()` for the save that follows, so that the hook below keeps the mark. */
    private bool $mortgageWritesActual = false;

    /**
     * Whoever writes `actual_minor` other than the mortgage code (a person through the line editor, an invoice, a utility reading,
     * the sheet import, a plain model update) takes the mark away: the amount is then not the bank's to move.
     */
    protected static function booted(): void
    {
        static::saving(static function (self $line): void {
            if (! $line->mortgageWritesActual && $line->isDirty('actual_minor')) {
                $line->actual_from_mortgage = false;
            }
        });

        static::saved(static function (self $line): void {
            $line->mortgageWritesActual = false;
        });
    }

    /**
     * Sets the actual to the bank's sum for the month and marks it so (or clears both with null). Not saved.
     */
    public function setActualFromMortgage(?int $minor): void
    {
        $this->actual_minor = $minor;
        $this->actual_from_mortgage = $minor !== null;
        $this->mortgageWritesActual = true;
    }

    /**
     * The line a cost makes in a month, from what the rules or the month's reading give: the planned amount, and the
     * reading total as the actual when the month has a reading. Nothing is converted or saved yet.
     */
    public static function forPlannedAmount(PlannedAmount $amount, CarbonImmutable $month, int $sortOrder): self
    {
        $line = new self([
            'cost_item_id' => $amount->item->id,
            'source' => LineSource::Rule,
            'item_name' => $amount->item->name,
            'group_name' => $amount->groupName,
            'split_rule' => $amount->splitRule,
            'currency' => $amount->original->currency,
            'planned_minor' => $amount->original->minor,
            'actual_minor' => $amount->basis === 'mortgage' ? null : $amount->actual?->minor,
            'planned_from_mortgage' => $amount->basis === 'mortgage',
            'occurred_on' => $month,
            'rate_overridden' => false,
            'from_savings_minor' => 0,
            'sort_order' => $sortOrder,
        ]);

        // The bank's sum, when every part has reported, is the line's actual and says where it comes from.
        if ($amount->basis === 'mortgage' && $amount->actual instanceof Money) {
            $line->setActualFromMortgage($amount->actual->minor);
        }

        return $line;
    }

    /**
     * A line's changes belong to the household of its month.
     */
    public function auditHouseholdId(): ?int
    {
        $month = $this->relationLoaded('month') ? $this->getRelation('month') : null;
        $householdId = $month instanceof CostMonth ? $month->household_id : $this->month()->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * @return BelongsTo<CostMonth, $this>
     */
    public function month(): BelongsTo
    {
        return $this->belongsTo(CostMonth::class, 'cost_month_id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<CostItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CostItem::class, 'cost_item_id');
    }

    /**
     * The invoice the line's actual amount was confirmed from; null for a line no invoice was put on, or whose import is gone.
     *
     * @return BelongsTo<InvoiceImport, $this>
     */
    public function invoiceImport(): BelongsTo
    {
        return $this->belongsTo(InvoiceImport::class);
    }

    /**
     * The sharers' frozen parts of the line; none while its month is open.
     *
     * @return HasMany<CostMonthLineShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(CostMonthLineShare::class)->orderBy('user_id');
    }

    /**
     * What the line counts, in its own currency: the actual amount when one was entered, else the planned one.
     */
    public function effective(): Money
    {
        return Money::of($this->actual_minor ?? $this->planned_minor, $this->currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => LineSource::class,
            'split_rule' => SplitRule::class,
            'occurred_on' => 'immutable_date',
            'rate_date' => 'immutable_date',
            'rate_overridden' => 'boolean',
            'planned_minor' => 'integer',
            'planned_from_mortgage' => 'boolean',
            'actual_from_mortgage' => 'boolean',
            'actual_minor' => 'integer',
            'base_minor' => 'integer',
            'from_savings_minor' => 'integer',
            'sort_order' => 'integer',
            'invoice_import_id' => 'integer',
            'category_id' => 'integer',
        ];
    }
}
