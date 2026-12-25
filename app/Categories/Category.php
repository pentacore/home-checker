<?php

declare(strict_types=1);

namespace App\Categories;

use App\Audit\Audited;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Database\Factories\Categories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What money goes to, such as food: a label the whole household shares, on its costs and the entries of its ledger. It
 * changes no amount and no split. Change it through `CategoryEditor`.
 *
 * `removed_at` says that it can no longer be chosen. What has it keeps it, and the row is never deleted while the household
 * exists. `key` is for the one the application looks for itself (`DefaultCategories::DEBTS`), whatever it is renamed to.
 *
 * @property int $id
 * @property int $household_id
 * @property string $name
 * @property string|null $key
 * @property int $sort_order
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'key', 'sort_order', 'removed_at'])]
#[UseFactory(CategoryFactory::class)]
class Category extends Model
{
    use Audited;

    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    /** The most categories a household can have; the removed ones do not count. */
    public const int LIMIT = 50;

    /** The most characters a name may have. */
    public const int NAME_MAX_LENGTH = 50;

    /**
     * A category's changes belong to its household.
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'removed_at' => 'immutable_datetime',
        ];
    }
}
