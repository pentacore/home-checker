<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Categories\Category;
use App\Models\User;
use App\Money\AsMoney;
use App\Money\Money;
use App\Personal\Debts\PersonalDebt;
use Carbon\CarbonImmutable;
use Database\Factories\PersonalExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something one person bought for themselves, on a day that may lie ahead. Write the money through `total`, which sets an
 * amount and its currency together. `base_minor` is the same in the household's base currency, at `rate` (null in the base
 * currency itself), so it is always known. `personal_debt_id` is the card that paid it; null for an account or cash.
 *
 * It is private, so it is not `Audited`: the trail is the household's. Only `ExpenseEditor` writes it, and `ExpenseSharer`
 * takes it away when it becomes an entry of the ledger.
 *
 * @property string $id
 * @property int $user_id
 * @property CarbonImmutable $spent_on
 * @property string $description
 * @property int $total_minor
 * @property string $currency
 * @property Money $total
 * @property string|null $rate
 * @property CarbonImmutable|null $rate_date
 * @property bool $rate_overridden
 * @property int $base_minor
 * @property int|null $category_id
 * @property string|null $personal_debt_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['spent_on', 'description', 'total', 'rate', 'rate_date', 'rate_overridden', 'base_minor', 'category_id', 'personal_debt_id'])]
#[UseFactory(PersonalExpenseFactory::class)]
class PersonalExpense extends Model
{
    /** @use HasFactory<PersonalExpenseFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * The card that paid it.
     *
     * @return BelongsTo<PersonalDebt, $this>
     */
    public function card(): BelongsTo
    {
        return $this->belongsTo(PersonalDebt::class, 'personal_debt_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'spent_on' => 'immutable_date',
            'total' => AsMoney::class.':total_minor,currency',
            'total_minor' => 'integer',
            'rate_date' => 'immutable_date',
            'rate_overridden' => 'boolean',
            'base_minor' => 'integer',
            'category_id' => 'integer',
        ];
    }
}
