<?php

declare(strict_types=1);

namespace App\Costs;

use App\Audit\Audited;
use App\Costs\Exceptions\MonthNotOpened;
use App\Households\Household;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Database\Factories\CostMonthFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A month of the household that is stored: open while its lines take amounts, closed when it is frozen. A month that
 * is only calculated from the rules is not stored and has no model.
 *
 * `month` is its first day. `payer_id` and `partner_id` are the two people it is split between, as they were when it
 * opened. `shared_total_minor` and `calculated_transfer_minor` are frozen when it closes. A transfer override and its
 * reason go together: the database holds both or neither.
 *
 * @property int $id
 * @property int $household_id
 * @property CarbonImmutable $month
 * @property MonthStatus $status
 * @property int $payer_id
 * @property int $partner_id
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable|null $closed_at
 * @property int|null $closed_by
 * @property int|null $shared_total_minor
 * @property int|null $calculated_transfer_minor
 * @property int|null $transfer_override_minor
 * @property string|null $transfer_override_reason
 * @property CarbonImmutable|null $transfer_received_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['month', 'status', 'payer_id', 'partner_id', 'opened_at', 'closed_at', 'closed_by', 'shared_total_minor', 'calculated_transfer_minor', 'transfer_override_minor', 'transfer_override_reason', 'transfer_received_at'])]
#[UseFactory(CostMonthFactory::class)]
class CostMonth extends Model
{
    use Audited;

    /** @use HasFactory<CostMonthFactory> */
    use HasFactory;

    /**
     * The month the household has opened, by its first day.
     *
     * @throws MonthNotOpened when the household has not opened it: a planned month has no lines, no transfer and nothing to close
     */
    public static function openedBy(Household $household, CarbonImmutable $month): self
    {
        $stored = $household->costMonths()->where('month', $month->toDateString())->first();

        return $stored instanceof self ? $stored : throw MonthNotOpened::for($month);
    }

    /**
     * Whether a rule that starts on `$from`, the first day of a month, can still be deleted: no stored month of the household
     * may rest on it, so it must start after the latest month the household has stored. A household with no stored month can
     * delete any rule. This is the one place that rule is decided, for cost versions and mortgage terms alike.
     */
    public static function startsAfterLatestStored(int $householdId, CarbonImmutable $from): bool
    {
        $latest = self::query()->where('household_id', $householdId)->max('month');

        return $latest === null || $from->toDateString() > CarbonImmutable::parse((string) $latest)->toDateString();
    }

    /**
     * Deletes a rule that starts on `$from`, the first day of a month, only if no stored month rests on it, deciding that
     * under a lock on the household's row. Without it a month could open between the check and the delete and rest on a rule
     * that is gone: opening a month takes a shared lock on the same row (`MonthOpener`), so the two wait for each other. Of a
     * delete and a month that opens at the same moment, either the month is stored first and the delete is refused, or the
     * rule is gone first and the month is built on what is left.
     *
     * @param  Closure(): mixed  $delete  Deletes the rule; runs inside the locked transaction.
     * @return bool whether the rule was deleted
     */
    public static function deleteRuleUnderLock(int $householdId, CarbonImmutable $from, Closure $delete): bool
    {
        return DB::transaction(function () use ($householdId, $from, $delete): bool {
            Household::query()->whereKey($householdId)->lockForUpdate()->firstOrFail();

            if (! self::startsAfterLatestStored($householdId, $from)) {
                return false;
            }

            $delete();

            return true;
        });
    }

    /**
     * A month's changes belong to its household.
     */
    public function auditHouseholdId(): ?int
    {
        return $this->household_id;
    }

    /**
     * A change of status is named for what it is: the month `closed`, or `reopened`, and not just `updated`.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function auditEvent(string $default, array $old, array $new): string
    {
        if ($default !== 'updated' || ! array_key_exists('status', $new)) {
            return $default;
        }

        return match ($new['status']) {
            MonthStatus::Closed->value => 'closed',
            MonthStatus::Open->value => 'reopened',
            default => $default,
        };
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    /**
     * The month's lines in the order they are listed.
     *
     * @return HasMany<CostMonthLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(CostMonthLine::class)->orderBy('sort_order')->orderBy('id')->chaperone('month');
    }

    /**
     * The people of the month besides the payer.
     *
     * @return HasMany<CostMonthMember, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(CostMonthMember::class)->orderBy('user_id')->chaperone('month');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month' => 'immutable_date',
            'status' => MonthStatus::class,
            'opened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
            'transfer_received_at' => 'immutable_datetime',
            'shared_total_minor' => 'integer',
            'calculated_transfer_minor' => 'integer',
            'transfer_override_minor' => 'integer',
        ];
    }
}
