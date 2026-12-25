<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Ledger\EntryKind;
use App\Ledger\LedgerEntry;
use App\Ledger\PartyType;
use App\Models\User;
use App\Personal\Debts\PersonalDebt;
use Carbon\CarbonImmutable;
use Database\Factories\CardMarkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * That one of a person's own cards paid an entry of the ledger. It counts only as long as they are the payer of the entry, it
 * is an expense, and the card is in use in its month: others can change the entry, and never learn that there is a mark.
 *
 * It is private, so it is not `Audited`: the trail is the household's. Only `CardMarks` writes it. It goes with the entry.
 *
 * @property string $id
 * @property int $user_id
 * @property int $ledger_entry_id
 * @property string $personal_debt_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read LedgerEntry $entry
 * @property-read PersonalDebt $card
 */
#[Table('personal_card_marks')]
#[Fillable(['ledger_entry_id', 'personal_debt_id'])]
#[UseFactory(CardMarkFactory::class)]
class CardMark extends Model
{
    /** @use HasFactory<CardMarkFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * Whether the mark says something: as long as it does not, the entry counts as if there were none.
     */
    public function counts(): bool
    {
        return $this->entry->kind === EntryKind::Expense
            && $this->entry->payer_type === PartyType::Member
            && $this->entry->payer_id === $this->user_id
            && $this->card->isCardInUseIn($this->entry->occurred_on);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<LedgerEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(LedgerEntry::class, 'ledger_entry_id');
    }

    /**
     * @return BelongsTo<PersonalDebt, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(PersonalDebt::class, 'personal_debt_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['ledger_entry_id' => 'integer'];
    }
}
