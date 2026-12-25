<?php

declare(strict_types=1);

namespace App\Personal;

use App\Money\AsMoney;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\PersonalPaymentPriceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a personal payment costs and how often it is paid from `valid_from`, the first day of a month, on. Write the money
 * through `amount`, which sets `amount_minor` and `currency` together. Not `Audited`, as the payment.
 *
 * @property string $id
 * @property string $personal_payment_id
 * @property int $amount_minor
 * @property string $currency
 * @property Money $amount
 * @property PaymentInterval $interval
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['amount', 'interval', 'valid_from'])]
#[UseFactory(PersonalPaymentPriceFactory::class)]
class PersonalPaymentPrice extends Model
{
    /** @use HasFactory<PersonalPaymentPriceFactory> */
    use HasFactory;

    use HasUuids;

    public function toPaymentPrice(): PaymentPrice
    {
        return new PaymentPrice($this->valid_from, $this->amount, $this->interval);
    }

    /**
     * @return BelongsTo<PersonalPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PersonalPayment::class, 'personal_payment_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => AsMoney::class.':amount_minor,currency',
            'interval' => PaymentInterval::class,
            'valid_from' => 'immutable_date',
        ];
    }
}
