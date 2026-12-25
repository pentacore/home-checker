<?php

declare(strict_types=1);

namespace App\Households;

use App\Audit\Audited;
use App\Categories\Category;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Invoices\InvoiceImport;
use App\Invoices\SupplierMatch;
use App\Ledger\LedgerEntry;
use App\Models\User;
use App\Mortgage\AmortisationRule;
use App\Mortgage\Mortgage;
use App\Mortgage\Property;
use Database\Factories\HouseholdFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $base_currency
 * @property int|null $payer_id
 * @property int $transfer_rounding_minor
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'base_currency', 'payer_id', 'transfer_rounding_minor'])]
#[UseFactory(HouseholdFactory::class)]
class Household extends Model
{
    use Audited;

    /** @use HasFactory<HouseholdFactory> */
    use HasFactory;

    /**
     * A household's changes belong to itself.
     */
    public function auditHouseholdId(): ?int
    {
        return $this->id;
    }

    /**
     * Locks the household's row for a write that must not run twice at once (making the one mortgage or property, counting
     * rows against a cap, deleting a part or a cost with its rules), as the first lock of the transaction (DECISIONS.md,
     * "Lock order"). `FOR NO KEY UPDATE` waits for another such lock and for a rule delete's `FOR UPDATE`, but not for the
     * `FOR KEY SHARE` every audited insert takes through its foreign key, so it never deadlocks against an audited write.
     */
    public static function lockForWrites(int $id): self
    {
        return self::query()->whereKey($id)->lock('for no key update')->firstOrFail();
    }

    /**
     * Locks the household's row for a write that no month may open past, such as a change of who contributes or pays, as the
     * first lock of the transaction. A month being opened holds `FOR KEY SHARE` on the row (`MonthOpener`), and only
     * `FOR UPDATE` waits for that: `lockForWrites` would let it by. Months are locked after it, in month order.
     */
    public static function lockAgainstOpening(int $id): self
    {
        return self::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Takes the household's shared lock before a stored month is locked. The audit of a change to the month takes it
     * anyway, through its foreign key: taken after the month's lock it would deadlock with a write that holds
     * `lockAgainstOpening` and waits for the month. It blocks nothing else.
     */
    public static function lockBeforeMonths(int $id): void
    {
        self::query()->whereKey($id)->lock('for key share')->firstOrFail();
    }

    /**
     * Who pays the bills. The others transfer to them what their contribution comes to.
     *
     * @return BelongsTo<User, $this>
     */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_id');
    }

    /**
     * @return HasMany<User, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * People without a login, used in the ledger.
     *
     * @return HasMany<Contact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /**
     * What the household's money goes to, in list order: those that can be chosen, then the removed ones.
     *
     * @return HasMany<Category, $this>
     */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class)->orderByRaw('removed_at IS NOT NULL')->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The headings the household's recurring costs are listed under.
     *
     * @return HasMany<CostGroup, $this>
     */
    public function costGroups(): HasMany
    {
        return $this->hasMany(CostGroup::class);
    }

    /**
     * The household's recurring costs.
     *
     * @return HasMany<CostItem, $this>
     */
    public function costItems(): HasMany
    {
        return $this->hasMany(CostItem::class);
    }

    /**
     * The household's stored months: the ones that were opened.
     *
     * @return HasMany<CostMonth, $this>
     */
    public function costMonths(): HasMany
    {
        return $this->hasMany(CostMonth::class)->chaperone('household');
    }

    /**
     * Who paid what for whom: the household's expenses, debts and payments.
     *
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class)->chaperone('household');
    }

    /**
     * The invoice PDFs uploaded to the household, and what became of them.
     *
     * @return HasMany<InvoiceImport, $this>
     */
    public function invoiceImports(): HasMany
    {
        return $this->hasMany(InvoiceImport::class)->chaperone('household');
    }

    /**
     * The cost items the household's suppliers' invoices were last put on.
     *
     * @return HasMany<SupplierMatch, $this>
     */
    public function supplierMatches(): HasMany
    {
        return $this->hasMany(SupplierMatch::class)->chaperone('household');
    }

    /**
     * The home the household's mortgage is on: one per household.
     *
     * @return HasOne<Property, $this>
     */
    public function property(): HasOne
    {
        return $this->hasOne(Property::class);
    }

    /**
     * The household's mortgage: one per household.
     *
     * @return HasOne<Mortgage, $this>
     */
    public function mortgage(): HasOne
    {
        return $this->hasOne(Mortgage::class);
    }

    /**
     * The household's amortisation requirement as data: bands of loan to value, effective-dated.
     *
     * @return HasMany<AmortisationRule, $this>
     */
    public function amortisationRules(): HasMany
    {
        return $this->hasMany(AmortisationRule::class)->orderByDesc('valid_from')->orderBy('ltv_over_percent')->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'transfer_rounding_minor' => 'integer',
        ];
    }
}
