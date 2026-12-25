<?php

declare(strict_types=1);

namespace App\Costs;

use App\Audit\Audited;
use App\Categories\Category;
use App\Costs\Events\CostRulesChanged;
use App\Households\Household;
use App\Invoices\SupplierMatch;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgagePart;
use App\Utilities\UsedMonth;
use App\Utilities\UtilityKind;
use App\Utilities\UtilityReading;
use Carbon\CarbonImmutable;
use Database\Factories\CostItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;

/**
 * A recurring cost of the household, such as the rent or the electricity. Its amounts arrive as versions; the item
 * itself only says what it is. Its currency and utility kind are fixed when it is made.
 *
 * `last_month` is the first day of the last month the item makes a line in; it makes none after it. `mortgage_id` links the
 * item to the household's mortgage, which makes it the Loan line: its planned amount in a month the mortgage has data for is
 * the mortgage's payment. A mortgage has at most one linked item. Linking changes no version of the item.
 *
 * `paid_month_after` says that a utility is paid the month after it is used: what counts in December was used in November.
 * It changes what is shown and no amount, so it can be turned on and off at any time.
 *
 * `category_id` is what the cost goes to, for every month it has a line in, earlier ones too: it is a label and no amount.
 *
 * @property int $id
 * @property int $household_id
 * @property int $cost_group_id
 * @property string $name
 * @property string $currency
 * @property UtilityKind|null $utility_kind
 * @property string|null $utility_unit
 * @property bool $paid_month_after
 * @property CarbonImmutable|null $last_month
 * @property int|null $mortgage_id
 * @property int|null $category_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['cost_group_id', 'name', 'currency', 'utility_kind', 'utility_unit', 'paid_month_after', 'last_month', 'mortgage_id', 'category_id'])]
#[UseFactory(CostItemFactory::class)]
class CostItem extends Model
{
    use Audited;

    /** @use HasFactory<CostItemFactory> */
    use HasFactory;

    /**
     * The database's default, so that a new item says it before it is read back.
     *
     * @var array<string, mixed>
     */
    #[Override]
    protected $attributes = [
        'paid_month_after' => false,
    ];

    /**
     * A change of the last month announces itself: the months after the earlier of the old and the new last month now
     * plan differently.
     *
     * Deleting an item deletes its versions and readings through their model first, so each writes its own audit row;
     * the database cascade is only a backstop. The versions' deletion announces itself once, from the earliest `valid_from`.
     */
    protected static function booted(): void
    {
        static::deleting(static function (self $item): void {
            foreach ($item->readings()->get() as $reading) {
                $reading->delete();
            }

            // Through the model, so each remembered supplier's deletion is audited; the database cascade is only a backstop.
            foreach ($item->supplierMatches()->get() as $match) {
                $match->delete();
            }

            $versions = $item->versions()->orderBy('valid_from')->get();

            foreach ($versions as $version) {
                $version->deleteWithItem();
            }

            $earliest = $versions->first();

            if ($earliest instanceof CostItemVersion) {
                event(new CostRulesChanged($item->household, $earliest->valid_from));
            }
        });

        // Linking an item to the mortgage or unlinking it changes what the months from the first month of the mortgage plan.
        static::updated(static function (self $item): void {
            if (! $item->wasChanged('mortgage_id')) {
                return;
            }

            $rawFirst = MortgagePart::query()
                ->whereIn('mortgage_id', Mortgage::query()->where('household_id', $item->household_id)->select('id'))
                ->min('opening_month');

            // A mortgage with no part has no month the link could change.
            if ($rawFirst !== null) {
                event(new CostRulesChanged($item->household, CarbonImmutable::parse((string) $rawFirst)->startOfMonth()));
            }
        });

        static::updated(static function (self $item): void {
            if (! $item->wasChanged('last_month')) {
                return;
            }

            $rawPrevious = $item->getRawOriginal('last_month');
            $previous = is_string($rawPrevious) ? CarbonImmutable::parse($rawPrevious) : null;
            $earliest = match (true) {
                ! $previous instanceof CarbonImmutable => $item->last_month,
                $item->last_month === null => $previous,
                default => $previous->min($item->last_month),
            };

            if (! $earliest instanceof CarbonImmutable) {
                return;
            }

            event(new CostRulesChanged($item->household, $earliest->addMonthNoOverflow()->startOfMonth()));
        });
    }

    /**
     * An item's changes belong to its household.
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
     * The mortgage the item is the Loan line of, when it is linked to one.
     *
     * @return BelongsTo<Mortgage, $this>
     */
    public function mortgage(): BelongsTo
    {
        return $this->belongsTo(Mortgage::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<CostGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(CostGroup::class, 'cost_group_id');
    }

    /**
     * The item's versions: what it costs and how it is split, from each `valid_from` on.
     *
     * @return HasMany<CostItemVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(CostItemVersion::class);
    }

    /**
     * The utility readings of the item, one per month. Only a utility item has any. Each knows this item without a query.
     *
     * @return HasMany<UtilityReading, $this>
     */
    public function readings(): HasMany
    {
        return $this->hasMany(UtilityReading::class)->chaperone('item');
    }

    /**
     * The first day of the month that what the utility costs in a month was used in; null for a cost that is not a utility.
     *
     * @param  CarbonImmutable  $month  Any day in the month the cost counts in.
     */
    public function usedMonth(CarbonImmutable $month): ?CarbonImmutable
    {
        return $this->utility_kind === null ? null : UsedMonth::of($month, $this->paid_month_after);
    }

    /**
     * The suppliers whose invoices were last put on this item.
     *
     * @return HasMany<SupplierMatch, $this>
     */
    public function supplierMatches(): HasMany
    {
        return $this->hasMany(SupplierMatch::class);
    }

    /**
     * The lines the item has made in stored months.
     *
     * @return HasMany<CostMonthLine, $this>
     */
    public function monthLines(): HasMany
    {
        return $this->hasMany(CostMonthLine::class);
    }

    /**
     * Whether a month holds a line of this item. Such an item cannot be deleted: a month keeps its history.
     */
    public function hasMonthLines(): bool
    {
        return $this->monthLines()->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'utility_kind' => UtilityKind::class,
            'paid_month_after' => 'boolean',
            'last_month' => 'immutable_date',
            'mortgage_id' => 'integer',
            'category_id' => 'integer',
        ];
    }
}
