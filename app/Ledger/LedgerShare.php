<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Audit\Audited;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\LedgerShareFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one party holds of an entry: in the currency of the entry (`amount_minor`) and in the base currency
 * (`base_amount_minor`). A party that is also the payer holds a share of their own, which is nobody's debt.
 *
 * @property int $id
 * @property int $ledger_entry_id
 * @property PartyType $party_type
 * @property int $party_id
 * @property int $amount_minor
 * @property int $base_amount_minor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['party_type', 'party_id', 'amount_minor', 'base_amount_minor'])]
#[UseFactory(LedgerShareFactory::class)]
class LedgerShare extends Model
{
    use Audited;

    /** @use HasFactory<LedgerShareFactory> */
    use HasFactory;

    /**
     * A share's changes belong to the household of its entry.
     */
    public function auditHouseholdId(): ?int
    {
        $entry = $this->relationLoaded('entry') ? $this->getRelation('entry') : null;
        $householdId = $entry instanceof LedgerEntry ? $entry->household_id : $this->entry()->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * @return BelongsTo<LedgerEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'ledger_entry_id');
    }

    public function party(): Party
    {
        return Party::of($this->party_type, $this->party_id);
    }

    /**
     * The share in the currency of its entry.
     */
    public function amount(): Money
    {
        return Money::of($this->amount_minor, $this->entry->currency);
    }

    /**
     * The share in the base currency of the household of its entry.
     */
    public function baseAmount(): Money
    {
        return Money::of($this->base_amount_minor, $this->entry->household->base_currency);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'party_type' => PartyType::class,
            'party_id' => 'integer',
            'amount_minor' => 'integer',
            'base_amount_minor' => 'integer',
        ];
    }
}
