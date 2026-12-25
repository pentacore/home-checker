<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Audit\Audited;
use App\Costs\CostMonth;
use App\Costs\Events\CostRulesChanged;
use Carbon\CarbonImmutable;
use Database\Factories\MortgagePartTermFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * The interest rate and the monthly amortisation of a mortgage part, in force from `valid_from`, the first day of a month,
 * until the part's next term. A change is a new term: an old one is never edited, only deleted while no month rests on it.
 *
 * `rate` is a percent string with four decimals (`"2.9500"`); never a float. The amortisation is in the household's base
 * currency.
 *
 * @property int $id
 * @property int $mortgage_part_id
 * @property CarbonImmutable $valid_from
 * @property string $rate
 * @property int $monthly_amortisation_minor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['valid_from', 'rate', 'monthly_amortisation_minor'])]
#[UseFactory(MortgagePartTermFactory::class)]
class MortgagePartTerm extends Model
{
    use Audited;

    /** @use HasFactory<MortgagePartTermFactory> */
    use HasFactory;

    /** The most terms a loan part can have; the projector loads every term of every part. */
    public const int MAX_PER_PART = 100;

    /**
     * Set while the term is deleted as part of deleting its part, which announces the change once for all terms.
     */
    private bool $deletedWithPart = false;

    /**
     * Adding or deleting a term announces itself, unconditionally: the months from its `valid_from` on may plan differently
     * (a cost linked to the mortgage does; for any other item it changes nothing).
     */
    protected static function booted(): void
    {
        $announce = static function (self $term): void {
            if (! $term->deletedWithPart) {
                event(new CostRulesChanged($term->part->owningHousehold(), $term->valid_from));
            }
        };

        static::created($announce);
        static::deleted($announce);

        static::updating(static function (self $term): void {
            throw_if($term->isDirty(), LogicException::class, 'A mortgage part term is never edited: add a new term instead.');
        });
    }

    /**
     * Deletes the term as part of deleting its part: the delete is audited, but the part announces it once.
     */
    public function deleteWithPart(): void
    {
        $this->deletedWithPart = true;

        $this->delete();
    }

    /**
     * A term's changes belong to the household of its part's mortgage.
     */
    public function auditHouseholdId(): ?int
    {
        $householdId = Mortgage::query()
            ->whereKey(MortgagePart::query()->whereKey($this->mortgage_part_id)->select('mortgage_id'))
            ->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * Whether the term can be deleted: no month may rest on it (it must start after the latest month the household has
     * stored, as a cost version must), and it is not the part's first term, without which the part has no rate from its
     * opening month on.
     */
    public function isDeletable(): bool
    {
        $part = $this->part;

        if ($this->valid_from->toDateString() <= $part->opening_month->toDateString()) {
            return false;
        }

        return CostMonth::startsAfterLatestStored($part->owningHousehold()->id, $this->valid_from);
    }

    /**
     * Deletes the term unless it is the part's first or a month rests on it, deciding the second again under the household's
     * lock (see `CostMonth::deleteRuleUnderLock`).
     *
     * @return bool whether the term was deleted
     */
    public function deleteIfDeletable(): bool
    {
        if ($this->valid_from->toDateString() <= $this->part->opening_month->toDateString()) {
            return false;
        }

        return CostMonth::deleteRuleUnderLock($this->part->owningHousehold()->id, $this->valid_from, fn (): ?bool => $this->delete());
    }

    /**
     * @return BelongsTo<MortgagePart, $this>
     */
    public function part(): BelongsTo
    {
        return $this->belongsTo(MortgagePart::class, 'mortgage_part_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date',
            'rate' => 'decimal:4',
            'monthly_amortisation_minor' => 'integer',
        ];
    }
}
