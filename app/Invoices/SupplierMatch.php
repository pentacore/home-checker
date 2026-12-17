<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Audit\Audited;
use App\Costs\CostItem;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Database\Factories\SupplierMatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The cost item a supplier's invoices went to the last time a person confirmed one, remembered so the next invoice of
 * that supplier is suggested the same item. `supplier_key` is the supplier's name as `InvoiceMatcher::supplierKey()`
 * normalises it; a household has one match per key.
 *
 * @property int $id
 * @property int $household_id
 * @property string $supplier_key
 * @property int $cost_item_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['supplier_key', 'cost_item_id'])]
#[UseFactory(SupplierMatchFactory::class)]
class SupplierMatch extends Model
{
    use Audited;

    /** @use HasFactory<SupplierMatchFactory> */
    use HasFactory;

    /**
     * A match belongs to its household.
     */
    public function auditHouseholdId(): ?int
    {
        return $this->household_id;
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return BelongsTo<CostItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CostItem::class, 'cost_item_id');
    }
}
