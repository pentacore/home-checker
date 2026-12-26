<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use Database\Factories\DebtLoanTermsFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The yearly interest in percent and the minimum of a loan of a collected debt from `valid_from`, the first day of a month, on,
 * as `LoanRate` says, in the currency of the debt. Not `Audited`, as the debt.
 *
 * @property string $id
 * @property string $loan_id
 * @property CarbonImmutable $valid_from
 * @property numeric-string $percent
 * @property int $minimum_minor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Table('personal_debt_loan_terms')]
#[Fillable(['valid_from', 'percent', 'minimum_minor'])]
#[UseFactory(DebtLoanTermsFactory::class)]
class DebtLoanTerms extends Model
{
    /** @use HasFactory<DebtLoanTermsFactory> */
    use HasFactory;

    use HasUuids;

    public function toLoanRate(): LoanRate
    {
        return new LoanRate($this->valid_from, $this->percent, $this->minimum_minor);
    }

    /**
     * @return BelongsTo<DebtLoan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(DebtLoan::class, 'loan_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date',
            'percent' => 'decimal:4',
        ];
    }
}
