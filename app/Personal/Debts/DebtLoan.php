<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use Database\Factories\DebtLoanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of the loans of a collected debt, with its balances and terms in the currency of the debt. `position` is the order they
 * were added in. `came_with_move` tells that it was a debt of its own before, which moved in when the loan started, and
 * `is_new` that it was taken in its first month, and not only followed from then. It is never both.
 *
 * It is private, so it is not `Audited`, as the debt. Only `LoanEditor` writes it.
 *
 * @property string $id
 * @property string $personal_debt_id
 * @property string $name
 * @property int $position
 * @property bool $came_with_move
 * @property bool $is_new
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, DebtLoanBalance> $balances
 * @property-read Collection<int, DebtLoanTerms> $terms
 */
#[Table('personal_debt_loans')]
#[Fillable(['name', 'position', 'came_with_move', 'is_new'])]
#[UseFactory(DebtLoanFactory::class)]
class DebtLoan extends Model
{
    /** @use HasFactory<DebtLoanFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * What the loan is projected from.
     */
    public function toLoanTerms(): LoanTerms
    {
        return new LoanTerms(
            $this->id,
            $this->balances->mapWithKeys(fn (DebtLoanBalance $balance): array => [$balance->month->format('Y-m') => $balance->balance_minor])->all(),
            array_values($this->terms->map(fn (DebtLoanTerms $terms): LoanRate => $terms->toLoanRate())->all()),
        );
    }

    /**
     * The first month anything can be entered for: that of its first balance and terms, which are never removed.
     */
    public function startsFrom(): CarbonImmutable
    {
        return $this->terms->firstOrFail()->valid_from;
    }

    /**
     * The terms that hold in a month; the first ones for a month before them.
     */
    public function termsIn(CarbonImmutable $month): DebtLoanTerms
    {
        return $this->terms->last(fn (DebtLoanTerms $terms): bool => $terms->valid_from <= $month) ?? $this->terms->firstOrFail();
    }

    /**
     * @return BelongsTo<PersonalDebt, $this>
     */
    public function debt(): BelongsTo
    {
        return $this->belongsTo(PersonalDebt::class, 'personal_debt_id');
    }

    /**
     * @return HasMany<DebtLoanBalance, $this>
     */
    public function balances(): HasMany
    {
        return $this->hasMany(DebtLoanBalance::class, 'loan_id')->orderBy('month');
    }

    /**
     * @return HasMany<DebtLoanTerms, $this>
     */
    public function terms(): HasMany
    {
        return $this->hasMany(DebtLoanTerms::class, 'loan_id')->orderBy('valid_from');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'came_with_move' => 'boolean',
            'is_new' => 'boolean',
        ];
    }
}
