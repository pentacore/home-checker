<?php

declare(strict_types=1);

namespace App\Costs;

use App\Audit\Audited;
use App\Costs\Events\CostRulesChanged;
use App\Money\AsMoney;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\CostItemVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * What a cost item costs and how it is split, in force from `valid_from`, the first day of a month, until the next
 * version of the item. A change is a new version: an old one is never edited, only deleted while no month rests on it.
 *
 * `amount_minor` is null only for a utility item, whose amount is estimated from readings. `currency` is the item's.
 * Read the money through `amount`, which is null when there is no amount.
 *
 * @property int $id
 * @property int $cost_item_id
 * @property int|null $amount_minor
 * @property string $currency
 * @property Money|null $amount
 * @property SplitRule $split_rule
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['amount_minor', 'currency', 'split_rule', 'valid_from'])]
#[UseFactory(CostItemVersionFactory::class)]
class CostItemVersion extends Model
{
    use Audited;

    /** @use HasFactory<CostItemVersionFactory> */
    use HasFactory;

    /**
     * Set while the version is deleted as part of deleting its item, which announces the change once for all versions.
     */
    private bool $deletedWithItem = false;

    /**
     * Adding or deleting a version announces itself: the months from its `valid_from` on now plan differently.
     */
    protected static function booted(): void
    {
        $announce = static function (self $version): void {
            if (! $version->deletedWithItem) {
                event(new CostRulesChanged($version->item->household, $version->valid_from));
            }
        };

        static::created($announce);
        static::deleted($announce);

        static::updating(static function (self $version): void {
            throw_if($version->isDirty(), LogicException::class, 'A cost item version is never edited: add a new version instead.');
        });
    }

    /**
     * Deletes the version as part of deleting its item: the delete is audited, but the item announces it once.
     */
    public function deleteWithItem(): void
    {
        $this->deletedWithItem = true;

        $this->delete();
    }

    /**
     * A version's changes belong to the household of its item.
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
     * Whether the version can be deleted: no month may rest on it. A version is only safe to delete when it starts
     * after the latest month the household has stored; a household with no stored month can delete any version. This
     * is decided by `CostMonth::startsAfterLatestStored`, the one place that rule lives.
     */
    public function isDeletable(): bool
    {
        $householdId = $this->item()->value('household_id');

        return CostMonth::startsAfterLatestStored(is_numeric($householdId) ? (int) $householdId : 0, $this->valid_from);
    }

    /**
     * Deletes the version unless a month rests on it, deciding that again under the household's lock (see
     * `CostMonth::deleteRuleUnderLock`).
     *
     * @return bool whether the version was deleted
     */
    public function deleteIfDeletable(): bool
    {
        $householdId = $this->item()->value('household_id');

        return CostMonth::deleteRuleUnderLock(is_numeric($householdId) ? (int) $householdId : 0, $this->valid_from, fn (): ?bool => $this->delete());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => AsMoney::class.':amount_minor,currency',
            'amount_minor' => 'integer',
            'split_rule' => SplitRule::class,
            'valid_from' => 'immutable_date',
        ];
    }
}
