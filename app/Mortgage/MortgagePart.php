<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Audit\Audited;
use App\Costs\Events\CostRulesChanged;
use App\Households\Household;
use Carbon\CarbonImmutable;
use Database\Factories\MortgagePartFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One loan of the mortgage with its own balance and rate. It opens in `opening_month`, the first day of a month, with
 * `opening_balance_minor` (the household's base currency); its rate and monthly amortisation come from its terms.
 * `rate_binding_ends_on` is only for a fixed part.
 *
 * @property int $id
 * @property int $mortgage_id
 * @property string $name
 * @property CarbonImmutable $opening_month
 * @property int $opening_balance_minor
 * @property RateType $rate_type
 * @property CarbonImmutable|null $rate_binding_ends_on
 * @property int $sort_order
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'opening_month', 'opening_balance_minor', 'rate_type', 'rate_binding_ends_on', 'sort_order'])]
#[UseFactory(MortgagePartFactory::class)]
class MortgagePart extends Model
{
    use Audited;

    /** @use HasFactory<MortgagePartFactory> */
    use HasFactory;

    /** The most loan parts a mortgage can have: every projection runs each part for up to 1 200 months. */
    public const int MAX_PER_MORTGAGE = 20;

    /**
     * Deleting a part deletes its terms through their model first, so each is audited; the database cascade is only a
     * backstop. The terms' deletion announces itself once, from the earliest `valid_from`.
     */
    protected static function booted(): void
    {
        static::deleting(static function (self $part): void {
            $terms = $part->terms()->get();

            foreach ($terms as $term) {
                $term->deleteWithPart();
            }

            $earliest = $terms->last();

            if ($earliest instanceof MortgagePartTerm) {
                event(new CostRulesChanged($part->owningHousehold(), $earliest->valid_from));
            }
        });
    }

    /**
     * A part's changes belong to the household of its mortgage.
     */
    public function auditHouseholdId(): ?int
    {
        $householdId = $this->mortgage()->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * Whether the bank has reported an actual for the part, which it can then no longer be deleted over: the actuals are
     * the history of the loan, and a part deleted under them would take it along.
     */
    public function hasActuals(): bool
    {
        return $this->actuals()->exists();
    }

    /**
     * The term in force in a month, the first day of it: the one with the latest `valid_from` that is not after it, or null
     * when the part's first term starts later. Reads the loaded `terms`.
     */
    public function termInForceIn(CarbonImmutable $month): ?MortgagePartTerm
    {
        return $this->terms
            ->filter(fn (MortgagePartTerm $term): bool => $term->valid_from->toDateString() <= $month->toDateString())
            ->sortByDesc(fn (MortgagePartTerm $term): string => $term->valid_from->toDateString())
            ->first();
    }

    /**
     * The currency of the part's money: the base currency of the household of its mortgage.
     */
    public function currency(): string
    {
        return $this->mortgage->household->base_currency;
    }

    /**
     * The household of the part's mortgage.
     */
    public function owningHousehold(): Household
    {
        return $this->mortgage->household;
    }

    /**
     * @return BelongsTo<Mortgage, $this>
     */
    public function mortgage(): BelongsTo
    {
        return $this->belongsTo(Mortgage::class);
    }

    /**
     * What the bank reported for the part, the latest month first.
     *
     * @return HasMany<MortgageActual, $this>
     */
    public function actuals(): HasMany
    {
        return $this->hasMany(MortgageActual::class)->orderByDesc('month')->chaperone('part');
    }

    /**
     * The part's terms, the one that starts latest first.
     *
     * @return HasMany<MortgagePartTerm, $this>
     */
    public function terms(): HasMany
    {
        return $this->hasMany(MortgagePartTerm::class)->orderByDesc('valid_from')->orderByDesc('id')->chaperone('part');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opening_month' => 'immutable_date',
            'opening_balance_minor' => 'integer',
            'rate_type' => RateType::class,
            'rate_binding_ends_on' => 'immutable_date',
            'sort_order' => 'integer',
        ];
    }
}
