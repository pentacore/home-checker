<?php

declare(strict_types=1);

namespace App\Personal;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\PersonalPaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A payment or an extra income of one person, with its prices. `shared` shows a payment to those the person shares picked
 * payments with, and is never set for money in. `last_month` is the first day of the last month anything is due. `category_id`
 * is that of its lines in every month.
 *
 * It is private, so it is not `Audited`: the trail is the household's. Only `PaymentEditor` writes it.
 *
 * @property string $id
 * @property int $user_id
 * @property string $name
 * @property PaymentDirection $direction
 * @property string|null $comment
 * @property bool $shared
 * @property CarbonImmutable|null $last_month
 * @property int|null $category_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, PersonalPaymentPrice> $prices
 */
#[Fillable(['name', 'direction', 'comment', 'shared', 'last_month', 'category_id'])]
#[UseFactory(PersonalPaymentFactory::class)]
class PersonalPayment extends Model
{
    /** @use HasFactory<PersonalPaymentFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * The months the payment falls due, by its prices and last month.
     */
    public function schedule(): PaymentSchedule
    {
        return new PaymentSchedule(
            array_values($this->prices->map(fn (PersonalPaymentPrice $price): PaymentPrice => $price->toPaymentPrice())->all()),
            $this->last_month,
        );
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<PersonalPaymentPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(PersonalPaymentPrice::class)->orderBy('valid_from');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'direction' => PaymentDirection::class,
            'shared' => 'boolean',
            'last_month' => 'immutable_date',
            'category_id' => 'integer',
        ];
    }
}
