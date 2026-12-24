<?php

declare(strict_types=1);

namespace App\Costs;

use App\Audit\Audited;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\CostMonthMemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person of a stored month who does not pay the bills. The amounts are in the household's base currency:
 * `fixed_minor` for a fixed contribution only, `calculated_minor` frozen when the month closes, and an override
 * together with its reason.
 *
 * @property int $id
 * @property int $cost_month_id
 * @property int $user_id
 * @property ContributionKind $kind
 * @property int|null $fixed_minor
 * @property int|null $calculated_minor
 * @property int|null $override_minor
 * @property string|null $override_reason
 * @property CarbonImmutable|null $received_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['cost_month_id', 'user_id', 'kind', 'fixed_minor', 'calculated_minor', 'override_minor', 'override_reason', 'received_at'])]
#[UseFactory(CostMonthMemberFactory::class)]
class CostMonthMember extends Model
{
    use Audited;

    /** @use HasFactory<CostMonthMemberFactory> */
    use HasFactory;

    /**
     * A person's changes belong to the household of the month.
     */
    public function auditHouseholdId(): ?int
    {
        $month = $this->relationLoaded('month') ? $this->getRelation('month') : null;
        $householdId = $month instanceof CostMonth ? $month->household_id : $this->month()->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * @return BelongsTo<CostMonth, $this>
     */
    public function month(): BelongsTo
    {
        return $this->belongsTo(CostMonth::class, 'cost_month_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The person as the month is calculated, with the amounts in the household's base currency.
     */
    public function toParticipant(string $currency): Participant
    {
        $money = static fn (?int $minor): ?Money => $minor === null ? null : Money::of($minor, $currency);

        return new Participant(
            $this->user_id,
            $this->kind,
            $money($this->fixed_minor),
            $money($this->override_minor),
            $this->override_reason,
            $this->received_at,
            $money($this->calculated_minor),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ContributionKind::class,
            'fixed_minor' => 'integer',
            'calculated_minor' => 'integer',
            'override_minor' => 'integer',
            'received_at' => 'immutable_datetime',
        ];
    }
}
