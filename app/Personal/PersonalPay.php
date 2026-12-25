<?php

declare(strict_types=1);

namespace App\Personal;

use App\Models\User;
use App\Money\AsMoney;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\PersonalPayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a person is paid after tax each month from `valid_from`, the first day of a month, on, in the household's currency.
 * The household's split goes by `MemberIncome` and never by this. Write the money through `amount`, which sets
 * `amount_minor` and `currency` together.
 *
 * It is private, so it is not `Audited`: the trail is the household's. Only `PaymentEditor` writes it.
 *
 * @property string $id
 * @property int $user_id
 * @property int $amount_minor
 * @property string $currency
 * @property Money $amount
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['amount', 'valid_from'])]
#[UseFactory(PersonalPayFactory::class)]
class PersonalPay extends Model
{
    /** @use HasFactory<PersonalPayFactory> */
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => AsMoney::class.':amount_minor,currency',
            'valid_from' => 'immutable_date',
        ];
    }
}
