<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use Database\Factories\DebtLoanBalanceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What was owed on a loan of a collected debt before the payment of `month`, the first day of a month, in the currency of the
 * debt. `borrowed_minor` is how much of it the person says is new borrowing, for the history alone. Not `Audited`, as the debt.
 *
 * @property string $id
 * @property string $loan_id
 * @property CarbonImmutable $month
 * @property int $balance_minor
 * @property int $borrowed_minor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Table('personal_debt_loan_balances')]
#[Fillable(['month', 'balance_minor', 'borrowed_minor'])]
#[UseFactory(DebtLoanBalanceFactory::class)]
class DebtLoanBalance extends Model
{
    /** @use HasFactory<DebtLoanBalanceFactory> */
    use HasFactory;

    use HasUuids;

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
            'month' => 'immutable_date',
        ];
    }
}
