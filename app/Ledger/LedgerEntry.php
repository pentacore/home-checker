<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Audit\Audited;
use App\Categories\Category;
use App\Households\Household;
use App\Money\AsMoney;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\LedgerEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who paid how much on a day, and (in its shares) who it was for. Write it through `EntryRecorder`, which makes the
 * shares add up to the total.
 *
 * `total` is the amount in `currency`, as set through `total`, which sets `total_minor` and `currency` together.
 * `base_total_minor` is the same in the household's base currency, at `rate` (null in the base currency itself).
 * `created_by` is a plain user id: the entry outlives the user.
 * `category_id` is what the money went to. Any kind of entry may have one; only an expense uses it.
 *
 * @property int $id
 * @property int $household_id
 * @property EntryKind $kind
 * @property CarbonImmutable $occurred_on
 * @property string $description
 * @property PartyType $payer_type
 * @property int $payer_id
 * @property string $currency
 * @property int $total_minor
 * @property Money $total
 * @property string|null $rate
 * @property CarbonImmutable|null $rate_date
 * @property bool $rate_overridden
 * @property int $base_total_minor
 * @property int|null $created_by
 * @property int|null $category_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['kind', 'occurred_on', 'description', 'payer_type', 'payer_id', 'total', 'rate', 'rate_date', 'rate_overridden', 'base_total_minor', 'created_by', 'category_id'])]
#[UseFactory(LedgerEntryFactory::class)]
class LedgerEntry extends Model
{
    use Audited;

    /** @use HasFactory<LedgerEntryFactory> */
    use HasFactory;

    /**
     * The most an entry may be, in minor units, in its own currency and in the base currency. Any number of entries a
     * household can write (the cap times 90 million still fits in a bigint) therefore sums without overflow.
     */
    public const int MAX_MINOR = 99_999_999_999;

    /**
     * An entry's changes belong to its household.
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
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<LedgerShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(LedgerShare::class)->chaperone('entry');
    }

    public function payer(): Party
    {
        return Party::of($this->payer_type, $this->payer_id);
    }

    /**
     * The total in the base currency of the household.
     */
    public function baseTotal(): Money
    {
        return Money::of($this->base_total_minor, $this->household->base_currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => EntryKind::class,
            'occurred_on' => 'immutable_date',
            'payer_type' => PartyType::class,
            'payer_id' => 'integer',
            'total' => AsMoney::class.':total_minor,currency',
            'total_minor' => 'integer',
            'rate_date' => 'immutable_date',
            'rate_overridden' => 'boolean',
            'base_total_minor' => 'integer',
            'created_by' => 'integer',
            'category_id' => 'integer',
        ];
    }
}
