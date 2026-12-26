<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Households\HouseholdPartState;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\PersonalMonthFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use SensitiveParameter;

/**
 * A month a person keeps, open or closed. `month` is its first day. A month that is only calculated has no model.
 *
 * `base_currency` is the household's when the month opened, and every amount here is in it. `pay_actual_minor` is typed. The
 * columns after `closed_at` are frozen when the month closes, and null while it is open and calculated each time it is shown.
 *
 * `counts_ledger` says whether loans, repayments and shared expenses of the ledger count in the month. It is false in the months
 * from before they did, also when one is opened again, and nothing changes it. `expenses_minor`, `moves_minor` and
 * `moves_out_minor` (what was lent and paid back by the person, which the net sum cannot tell) are frozen too, and null in a month
 * closed before there were any.
 *
 * It is private, so it is not `Audited`: the trail is the household's. Only `PersonalMonthEditor` writes it.
 *
 * @property int $id
 * @property int $user_id
 * @property CarbonImmutable $month
 * @property MonthStatus $status
 * @property string $base_currency
 * @property int|null $pay_actual_minor
 * @property CarbonImmutable|null $closed_at
 * @property int|null $pay_minor
 * @property PaySource|null $pay_source
 * @property HouseholdPartState|null $household_state
 * @property int|null $household_minor
 * @property bool|null $household_incomplete
 * @property int|null $left_minor
 * @property int|null $spread_minor
 * @property bool $counts_ledger
 * @property int|null $expenses_minor
 * @property int|null $moves_minor
 * @property int|null $moves_out_minor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 * @property-read Collection<int, PersonalMonthLine> $lines
 */
#[Fillable([
    'month', 'status', 'base_currency', 'pay_actual_minor', 'closed_at', 'pay_minor', 'pay_source', 'household_state', 'household_minor',
    'household_incomplete', 'left_minor', 'spread_minor', 'expenses_minor', 'moves_minor', 'moves_out_minor',
])]
#[UseFactory(PersonalMonthFactory::class)]
class PersonalMonth extends Model
{
    /** @use HasFactory<PersonalMonthFactory> */
    use HasFactory;

    /** As the table has it, so that a month that was just opened says it too. */
    #[Override]
    protected $attributes = ['counts_ledger' => true];

    /**
     * A month the person has opened.
     *
     * @throws ModelNotFoundException when they have not
     */
    public static function openedBy(User $owner, CarbonImmutable $month): self
    {
        return $owner->personalMonths()->where('month', $month->toDateString())->firstOrFail();
    }

    /**
     * An amount of the month in its currency.
     */
    public function money(#[SensitiveParameter] ?int $minor): ?Money
    {
        return $minor === null ? null : Money::of($minor, $this->base_currency);
    }

    /**
     * The place after the last line, as the lines are stored now.
     */
    public function nextSortOrder(): int
    {
        $last = $this->lines()->reorder()->max('sort_order');

        return is_numeric($last) ? (int) $last + 1 : 0;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<PersonalMonthLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PersonalMonthLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month' => 'immutable_date',
            'status' => MonthStatus::class,
            'closed_at' => 'immutable_datetime',
            'pay_source' => PaySource::class,
            'household_state' => HouseholdPartState::class,
            'household_incomplete' => 'boolean',
            'counts_ledger' => 'boolean',
        ];
    }
}
