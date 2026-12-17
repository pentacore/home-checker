<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Audit\Audited;
use App\Money\AsMoney;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\PropertyValuationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the property was worth on a day, in the household's base currency. A purchase and a revaluation are the ones the
 * amortisation requirement is measured against; an estimate is only a guess and never changes it.
 *
 * @property int $id
 * @property int $property_id
 * @property CarbonImmutable $valued_on
 * @property int $amount_minor
 * @property string $currency
 * @property Money $amount
 * @property ValuationKind $kind
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['valued_on', 'amount_minor', 'currency', 'kind', 'note'])]
#[UseFactory(PropertyValuationFactory::class)]
class PropertyValuation extends Model
{
    use Audited;

    /** @use HasFactory<PropertyValuationFactory> */
    use HasFactory;

    /** The most valuations a property can have; the projector and the amortisation status load them all. */
    public const int MAX_PER_PROPERTY = 100;

    /**
     * A valuation's changes belong to the household of its property.
     */
    public function auditHouseholdId(): ?int
    {
        $householdId = $this->property()->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * Whether the amortisation requirement is measured against this valuation: true for a purchase and a revaluation.
     */
    public function counts_for_amortisation(): bool
    {
        return $this->kind->countsForAmortisation();
    }

    /**
     * @return BelongsTo<Property, $this>
     */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => AsMoney::class.':amount_minor,currency',
            'amount_minor' => 'integer',
            'kind' => ValuationKind::class,
            'valued_on' => 'immutable_date',
        ];
    }
}
