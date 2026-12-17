<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Audit\Audited;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Database\Factories\PropertyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The home the household's mortgage is on: one per household. What it is worth over time is its valuations.
 *
 * @property int $id
 * @property int $household_id
 * @property string $name
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name'])]
#[UseFactory(PropertyFactory::class)]
class Property extends Model
{
    use Audited;

    /** @use HasFactory<PropertyFactory> */
    use HasFactory;

    /**
     * A property's changes belong to its household.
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
     * What the property was worth, and when.
     *
     * @return HasMany<PropertyValuation, $this>
     */
    public function valuations(): HasMany
    {
        return $this->hasMany(PropertyValuation::class);
    }
}
