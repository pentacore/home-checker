<?php

declare(strict_types=1);

namespace App\Personal;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\PersonalShareFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one person lets another member of the household see of their personal data.
 *
 * `includes_expenses` is the owner's answer to whether the whole page has their expenses, their overview and which card paid:
 * null when they have not been asked, for a page shared before there were any. Only a yes (`includesExpenses()`) gives them.
 *
 * It is private, so it is not `Audited`: the trail is the household's. Only `PersonalShares` writes it.
 *
 * @property int $id
 * @property int $owner_id
 * @property int $recipient_id
 * @property ShareLevel $level
 * @property bool|null $includes_expenses
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $owner
 * @property-read User $recipient
 */
#[Fillable(['owner_id', 'recipient_id', 'level', 'includes_expenses'])]
#[UseFactory(PersonalShareFactory::class)]
class PersonalShare extends Model
{
    /** @use HasFactory<PersonalShareFactory> */
    use HasFactory;

    /**
     * Whether the reader may see the owner's expenses and what is worked out from them. An unanswered share says no.
     */
    public function includesExpenses(): bool
    {
        return $this->level === ShareLevel::All && $this->includes_expenses === true;
    }

    /**
     * Whose data it is.
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Who may see it.
     *
     * @return BelongsTo<User, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /**
     * The shares that give anything: between two active members of the same household.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function inForce(Builder $query): void
    {
        $query->whereHas('owner', fn (Builder $owner) => $owner
            ->whereNull('deactivated_at')
            ->whereIn('household_id', User::query()
                ->select('household_id')
                ->whereColumn('users.id', 'personal_shares.recipient_id')
                ->whereNull('deactivated_at')));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'level' => ShareLevel::class,
            'includes_expenses' => 'boolean',
        ];
    }
}
