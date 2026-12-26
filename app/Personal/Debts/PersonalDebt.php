<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\PersonalDebtFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use SensitiveParameter;

/**
 * A debt of one person, with what is entered about it: balances, rates and how it is paid, all in `currency`. `shared` shows
 * its payment to those the person shares picked payments with, and is never set for a card. `ended_from` is the first day of
 * the first month a card is no longer used. `category_id` is that of its lines in every month.
 *
 * A debt of the kind `Collected` has loans in place of balances and rates of its own. One that became part of such a debt has
 * that one as `movedTo`, from the first day of the month `moved_from`.
 *
 * `is_new` tells that it was taken in its first month, and not only followed from then; those of a collected debt are its loans.
 *
 * It is private, so it is not `Audited`: the trail is the household's. Only `DebtEditor` and `LoanEditor` write it.
 *
 * @property string $id
 * @property int $user_id
 * @property string $name
 * @property DebtKind $kind
 * @property string $currency
 * @property string|null $comment
 * @property bool $shared
 * @property CarbonImmutable|null $ended_from
 * @property int|null $category_id
 * @property bool $is_new
 * @property string|null $moved_to_id
 * @property CarbonImmutable|null $moved_from
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, PersonalDebtBalance> $balances
 * @property-read Collection<int, PersonalDebtRate> $rates
 * @property-read Collection<int, PersonalDebtPlan> $plans
 * @property-read Collection<int, DebtLoan> $loans
 * @property-read Collection<int, OlderBalance> $olderBalances
 */
#[Fillable(['name', 'kind', 'currency', 'comment', 'shared', 'ended_from', 'category_id', 'moved_to_id', 'moved_from', 'is_new'])]
#[UseFactory(PersonalDebtFactory::class)]
class PersonalDebt extends Model
{
    /** @use HasFactory<PersonalDebtFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * What the debt is projected from.
     *
     * @param  array<string, int>  $paid  by month (`Y-m`): what was paid, 0 when nothing was; a month left out goes by the plan
     */
    public function terms(#[SensitiveParameter] array $paid = []): DebtTerms
    {
        return new DebtTerms(
            $this->kind,
            $this->currency,
            $this->balances->mapWithKeys(fn (PersonalDebtBalance $balance): array => [$balance->month->format('Y-m') => $balance->balance_minor])->all(),
            array_values($this->rates->map(fn (PersonalDebtRate $rate): DebtRate => $rate->toDebtRate())->all()),
            array_values($this->plans->map(fn (PersonalDebtPlan $plan): DebtPlan => $plan->toDebtPlan())->all()),
            $paid,
            $this->ended_from,
            $this->moved_from,
        );
    }

    /**
     * What a collected debt is projected from.
     *
     * @param  array<string, int>  $paid  as of `terms()`
     */
    public function collectedTerms(#[SensitiveParameter] array $paid = []): CollectedTerms
    {
        return new CollectedTerms(
            $this->currency,
            array_values($this->loans->map(fn (DebtLoan $loan): LoanTerms => $loan->toLoanTerms())->all()),
            array_values($this->plans->map(fn (PersonalDebtPlan $plan): DebtPlan => $plan->toDebtPlan())->all()),
            $paid,
        );
    }

    /**
     * The first month there is a balance for, where the projection starts; of a collected debt where its first plan does.
     */
    public function firstMonth(): CarbonImmutable
    {
        return $this->kind === DebtKind::Collected ? $this->startsFrom() : $this->balances->firstOrFail()->month;
    }

    /**
     * The first month anything can be entered for: where the first rate starts, which is never removed. Later than this is
     * `firstMonth()` only when the first balance was removed, and that can be entered again. A collected debt has no rate, and
     * goes by its first plan, which is never removed either.
     */
    public function startsFrom(): CarbonImmutable
    {
        return $this->kind === DebtKind::Collected ? $this->plans->firstOrFail()->valid_from : $this->rates->firstOrFail()->valid_from;
    }

    /**
     * Whether it is a card that can have paid something on the day: from the first month it is entered for up to the month it
     * is ended or moved.
     */
    public function isCardInUseIn(CarbonImmutable $day): bool
    {
        $month = $day->startOfMonth();

        return $this->kind->isCard() && $month >= $this->startsFrom()
            && array_all([$this->ended_from, $this->moved_from], fn (?CarbonImmutable $end): bool => ! $end instanceof CarbonImmutable || $month < $end);
    }

    /**
     * Whether it is, or will be, part of a collected debt.
     */
    public function isMoved(): bool
    {
        return $this->moved_from instanceof CarbonImmutable;
    }

    /**
     * Whether it is part of a collected debt in the month, so that nothing of its own is entered or paid then.
     */
    public function isMovedIn(CarbonImmutable $month): bool
    {
        return $this->moved_from instanceof CarbonImmutable && $month >= $this->moved_from;
    }

    /**
     * The loans a collected debt began with: those that start in its first month.
     *
     * @return Collection<int, DebtLoan>
     */
    public function firstLoans(): Collection
    {
        $first = $this->startsFrom();

        return $this->loans->loadMissing('terms')->filter(fn (DebtLoan $loan): bool => $loan->startsFrom()->equalTo($first));
    }

    /**
     * Those of them that were owed before that month, and not as part of a debt that moved in: what the older balances of a
     * collected debt are about. It has none without such a loan.
     *
     * @return Collection<int, DebtLoan>
     */
    public function loansWithOlder(): Collection
    {
        return $this->firstLoans()->reject(fn (DebtLoan $loan): bool => $loan->came_with_move || $loan->is_new);
    }

    /**
     * How the debt is paid in a month: the plan in force then, or the first one before it has started.
     */
    public function planIn(CarbonImmutable $month): PersonalDebtPlan
    {
        return $this->plans->last(fn (PersonalDebtPlan $plan): bool => $plan->valid_from <= $month) ?? $this->plans->firstOrFail();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The collected debt it became part of.
     *
     * @return BelongsTo<self, $this>
     */
    public function movedTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'moved_to_id');
    }

    /**
     * Those of a collected debt, in the order they were added.
     *
     * @return HasMany<DebtLoan, $this>
     */
    public function loans(): HasMany
    {
        return $this->hasMany(DebtLoan::class)->orderBy('position');
    }

    /**
     * @return HasMany<PersonalDebtBalance, $this>
     */
    public function balances(): HasMany
    {
        return $this->hasMany(PersonalDebtBalance::class)->orderBy('month');
    }

    /**
     * What was owed before the debt was followed, which only its history shows.
     *
     * @return HasMany<OlderBalance, $this>
     */
    public function olderBalances(): HasMany
    {
        return $this->hasMany(OlderBalance::class)->orderBy('month');
    }

    /**
     * @return HasMany<PersonalDebtRate, $this>
     */
    public function rates(): HasMany
    {
        return $this->hasMany(PersonalDebtRate::class)->orderBy('valid_from');
    }

    /**
     * @return HasMany<PersonalDebtPlan, $this>
     */
    public function plans(): HasMany
    {
        return $this->hasMany(PersonalDebtPlan::class)->orderBy('valid_from');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => DebtKind::class,
            'shared' => 'boolean',
            'ended_from' => 'immutable_date',
            'category_id' => 'integer',
            'moved_from' => 'immutable_date',
            'is_new' => 'boolean',
        ];
    }
}
