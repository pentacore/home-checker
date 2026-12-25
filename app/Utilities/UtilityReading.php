<?php

declare(strict_types=1);

namespace App\Utilities;

use App\Audit\Audited;
use App\Costs\CostItem;
use App\Money\AsMoney;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\UtilityReadingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a utility cost item was read at in one month: the month's raw `inputs` and the `total` computed from them when
 * the reading was saved. A reading is the month's input and not a rule, so it is replaced in place, with an audit row.
 *
 * `month` is the first day of the month the cost counts in, which for a utility paid the month after is not the month it was
 * used in: `usedMonth()` says which that is. `inputs` has the shape of `ElectricityInputs::toArray()` or
 * `MeteredInputs::toArray()`, by the kind of the item. `currency` is the item's.
 *
 * @property int $id
 * @property int $cost_item_id
 * @property CarbonImmutable $month
 * @property array<string, mixed> $inputs
 * @property int $total_minor
 * @property string $currency
 * @property Money $total
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['month', 'inputs', 'total'])]
#[UseFactory(UtilityReadingFactory::class)]
class UtilityReading extends Model
{
    use Audited;

    /** @use HasFactory<UtilityReadingFactory> */
    use HasFactory;

    /**
     * A reading's changes belong to the household of its item.
     */
    public function auditHouseholdId(): ?int
    {
        $householdId = $this->item()->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * @return BelongsTo<CostItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CostItem::class, 'cost_item_id');
    }

    /**
     * The first day of the month the utility was used in, by the item's setting as it is now.
     */
    public function usedMonth(): CarbonImmutable
    {
        return UsedMonth::of($this->month, $this->item->paid_month_after);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month' => 'immutable_date',
            'inputs' => 'array',
            'total' => AsMoney::class.':total_minor,currency',
            'total_minor' => 'integer',
        ];
    }
}
