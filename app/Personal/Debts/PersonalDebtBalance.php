<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use Database\Factories\PersonalDebtBalanceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What was owed before the payment of `month`, the first day of a month, in the currency of the debt; for a debt that is not a
 * card without interest not yet paid. `borrowed_minor` is how much of it the person says is new borrowing, for the history alone.
 * Not `Audited`, as the debt.
 *
 * @property string $id
 * @property string $personal_debt_id
 * @property CarbonImmutable $month
 * @property int $balance_minor
 * @property int $borrowed_minor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['month', 'balance_minor', 'borrowed_minor'])]
#[UseFactory(PersonalDebtBalanceFactory::class)]
class PersonalDebtBalance extends Model
{
    /** @use HasFactory<PersonalDebtBalanceFactory> */
    use HasFactory;

    use HasUuids;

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
            'month' => 'immutable_date',
        ];
    }
}
