<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use Database\Factories\PersonalDebtRateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The yearly interest in percent and the fee per payment of a debt from `valid_from`, the first day of a month, on, the fee in
 * the currency of the debt. Not `Audited`, as the debt.
 *
 * @property string $id
 * @property string $personal_debt_id
 * @property CarbonImmutable $valid_from
 * @property numeric-string $percent
 * @property int $fee_minor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['valid_from', 'percent', 'fee_minor'])]
#[UseFactory(PersonalDebtRateFactory::class)]
class PersonalDebtRate extends Model
{
    /** @use HasFactory<PersonalDebtRateFactory> */
    use HasFactory;

    use HasUuids;

    public function toDebtRate(): DebtRate
    {
        return new DebtRate($this->valid_from, $this->percent, $this->fee_minor);
    }

    /**
     * @return BelongsTo<PersonalDebt, $this>
     */
    public function debt(): BelongsTo
    {
        return $this->belongsTo(PersonalDebt::class, 'personal_debt_id');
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
