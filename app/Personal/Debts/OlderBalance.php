<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use Database\Factories\OlderBalanceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What was owed in `month`, the first day of a month before the debt was followed, in the currency of the debt. Only the
 * history shows it: no month and no forecast goes by it. On a collected debt it is the sum of the loans it began with that
 * did not come with a move and are not new.
 *
 * Not `Audited`, as the debt. Only `OlderBalances` writes it.
 *
 * @property string $id
 * @property string $personal_debt_id
 * @property CarbonImmutable $month
 * @property int $balance_minor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Table('personal_debt_older_balances')]
#[Fillable(['month', 'balance_minor'])]
#[UseFactory(OlderBalanceFactory::class)]
class OlderBalance extends Model
{
    /** @use HasFactory<OlderBalanceFactory> */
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
