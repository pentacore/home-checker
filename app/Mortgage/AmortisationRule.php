<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Audit\Audited;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Database\Factories\AmortisationRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One band of the amortisation requirement, in force from `valid_from`: above `ltv_over_percent` of loan to value, at least
 * `required_percent` of the highest credit must be amortised a year. A generation is every row with the latest `valid_from`
 * on or before a day; its band for a loan to value is the row with the highest edge strictly below it (an edge of zero covers
 * the rest). The advisor reads them, the household can add and delete them.
 *
 * A row is never edited, as a cost version and a mortgage term are not: editing an old rule would rewrite history. A change is
 * a new generation from a later day (every band of it), and a mistaken row is deleted; both are in the audit trail.
 *
 * Both percents are strings with two decimals (`"70.00"`), never a float.
 *
 * @property int $id
 * @property int $household_id
 * @property CarbonImmutable $valid_from
 * @property numeric-string $ltv_over_percent
 * @property numeric-string $required_percent
 * @property string $source
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['valid_from', 'ltv_over_percent', 'required_percent', 'source'])]
#[UseFactory(AmortisationRuleFactory::class)]
class AmortisationRule extends Model
{
    use Audited;

    /** @use HasFactory<AmortisationRuleFactory> */
    use HasFactory;

    /** The most rows a household can hold: both generations of the law and a good many of its own. */
    public const int MAX_PER_HOUSEHOLD = 200;

    protected static function booted(): void
    {
        static::updating(static function (self $rule): void {
            throw_if($rule->isDirty(), LogicException::class, 'An amortisation rule is never edited: add a new generation from a later day instead.');
        });
    }

    /**
     * A rule's changes belong to its household.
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
            'valid_from' => 'immutable_date',
            'ltv_over_percent' => 'decimal:2',
            'required_percent' => 'decimal:2',
        ];
    }
}
