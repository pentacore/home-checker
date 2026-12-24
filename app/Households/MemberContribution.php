<?php

declare(strict_types=1);

namespace App\Households;

use App\Audit\Audited;
use App\Costs\ContributionKind;
use App\Households\Concerns\HasValidFrom;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\MemberContributionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How a member contributes from `valid_from`, the first day of a month, on. `amount_minor` is the amount per month of a
 * `fixed` contribution and null for the other kinds, while `currency` is always set. The payer's own contribution is
 * dormant while they pay the bills.
 *
 * @property int $id
 * @property int $user_id
 * @property ContributionKind $kind
 * @property int|null $amount_minor
 * @property string $currency
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['user_id', 'kind', 'amount_minor', 'currency', 'valid_from'])]
#[UseFactory(MemberContributionFactory::class)]
class MemberContribution extends Model
{
    use Audited;

    /** @use HasFactory<MemberContributionFactory> */
    use HasFactory;

    use HasValidFrom;

    /**
     * A contribution belongs to the household of its member.
     */
    public function auditHouseholdId(): ?int
    {
        $householdId = $this->user()->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ContributionKind::class,
            'amount_minor' => 'integer',
            'valid_from' => 'immutable_date',
        ];
    }
}
