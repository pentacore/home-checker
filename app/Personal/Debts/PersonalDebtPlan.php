<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use Database\Factories\PersonalDebtPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How a debt is paid from `valid_from`, the first day of a month, on, as `DebtPlan` says, in the currency of the debt. Not
 * `Audited`, as the debt.
 *
 * @property string $id
 * @property string $personal_debt_id
 * @property CarbonImmutable $valid_from
 * @property PaymentWay $way
 * @property int $amount_minor
 * @property numeric-string|null $percent
 * @property PaymentInterval $interval
 * @property CarbonImmutable $due_from
 * @property int $purchases_minor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['valid_from', 'way', 'amount_minor', 'percent', 'interval', 'due_from', 'purchases_minor'])]
#[UseFactory(PersonalDebtPlanFactory::class)]
class PersonalDebtPlan extends Model
{
    /** @use HasFactory<PersonalDebtPlanFactory> */
    use HasFactory;

    use HasUuids;

    public function toDebtPlan(): DebtPlan
    {
        return new DebtPlan($this->valid_from, $this->way, $this->amount_minor, $this->percent, $this->interval, $this->due_from, $this->purchases_minor);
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
            'way' => PaymentWay::class,
            'percent' => 'decimal:2',
            'interval' => PaymentInterval::class,
            'due_from' => 'immutable_date',
        ];
    }
}
