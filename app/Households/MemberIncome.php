<?php

declare(strict_types=1);

namespace App\Households;

use App\Audit\Audited;
use App\Costs\CostMonth;
use App\Households\Concerns\HasValidFrom;
use App\Models\User;
use App\Money\AsMoney;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\MemberIncomeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A member's monthly income from `valid_from` on. Write it through `amount`, which
 * sets `amount_minor` and `currency` together.
 *
 * @property int $id
 * @property int $user_id
 * @property int $amount_minor
 * @property string $currency
 * @property Money $amount
 * @property Carbon $valid_from
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'amount', 'valid_from'])]
#[UseFactory(MemberIncomeFactory::class)]
class MemberIncome extends Model
{
    use Audited;

    /** @use HasFactory<MemberIncomeFactory> */
    use HasFactory;

    use HasValidFrom;

    /**
     * An income belongs to the household of its member.
     */
    public function auditHouseholdId(): ?int
    {
        $householdId = $this->user()->value('household_id');

        return is_numeric($householdId) ? (int) $householdId : null;
    }

    /**
     * Deletes the income unless a stored month rests on it: a month splits by the incomes in force on its first day, so
     * only an income that starts after the latest stored month of the household can go. Decided under the household's
     * lock, as a cost version or a loan term is (`CostMonth::deleteRuleUnderLock`), and audited through the model.
     *
     * @return bool whether the income was deleted
     */
    public function deleteIfDeletable(): bool
    {
        $householdId = $this->auditHouseholdId();

        return CostMonth::deleteRuleUnderLock($householdId ?? 0, CarbonImmutable::parse($this->valid_from), fn (): ?bool => $this->delete());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => AsMoney::class.':amount_minor,currency',
            'valid_from' => 'date',
        ];
    }
}
