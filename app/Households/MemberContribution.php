<?php

declare(strict_types=1);

namespace App\Households;

use App\Audit\Audited;
use App\Costs\ContributionKind;
use App\Households\Concerns\HasValidFrom;
use App\Models\User;
use App\Money\Money;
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
     * Stores what a member contributes from the first day of a month on, in place of a version that starts the same day.
     * It touches no month: `ContributionEditor` and `PayerChanger` call it under the household's lock.
     */
    public static function put(User $member, CarbonImmutable $from, ContributionKind $kind, ?Money $amount, string $currency): self
    {
        return $member->contributions()->updateOrCreate(
            ['valid_from' => $from->toDateString()],
            ['kind' => $kind, 'amount_minor' => $amount?->minor, 'currency' => $currency],
        );
    }

    /**
     * Deletes the versions of a member that start after a day, one by one so that each is in the audit trail.
     */
    public static function deleteAfter(User $member, CarbonImmutable $day): void
    {
        $member->contributions()->where('valid_from', '>', $day->toDateString())->orderBy('valid_from')->get()
            ->each(fn (self $version): ?bool => $version->delete());
    }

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
