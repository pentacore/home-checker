<?php

declare(strict_types=1);

namespace App\Costs;

use App\Audit\Audited;
use App\Households\Household;
use Database\Factories\CostGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A heading the household's recurring costs are listed under, such as Boende. Its split rule is the default for the
 * costs in it.
 *
 * @property int $id
 * @property int $household_id
 * @property string $name
 * @property int $sort_order
 * @property SplitRule $default_split_rule
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'sort_order', 'default_split_rule'])]
#[UseFactory(CostGroupFactory::class)]
class CostGroup extends Model
{
    use Audited;

    /** @use HasFactory<CostGroupFactory> */
    use HasFactory;

    /**
     * A group's changes belong to its household.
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
     * @return HasMany<CostItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CostItem::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'default_split_rule' => SplitRule::class,
        ];
    }
}
