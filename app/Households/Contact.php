<?php

declare(strict_types=1);

namespace App\Households;

use App\Audit\Audited;
use App\Ledger\LedgerEntry;
use App\Ledger\LedgerShare;
use App\Ledger\PartyType;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A person without a login, such as a grandparent who shares in a ledger expense.
 *
 * @property int $id
 * @property int $household_id
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['household_id', 'name'])]
#[UseFactory(ContactFactory::class)]
class Contact extends Model
{
    use Audited;

    /** @use HasFactory<ContactFactory> */
    use HasFactory;

    /**
     * A contact's changes belong to its household.
     */
    public function auditHouseholdId(): ?int
    {
        return $this->household_id;
    }

    /**
     * Whether the contact is a party of a ledger entry, as its payer or in one of its shares. Such a contact cannot be
     * deleted, or the history of who owes whom would lose a person.
     */
    public function isInUse(): bool
    {
        return LedgerEntry::query()->where('payer_type', PartyType::Contact->value)->where('payer_id', $this->id)->exists()
            || LedgerShare::query()->where('party_type', PartyType::Contact->value)->where('party_id', $this->id)->exists();
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
