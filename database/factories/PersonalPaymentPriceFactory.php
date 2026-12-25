<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Money\Money;
use App\Personal\PaymentInterval;
use App\Personal\PersonalPayment;
use App\Personal\PersonalPaymentPrice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalPaymentPrice>
 */
class PersonalPaymentPriceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Paid every month from August 2026. Set `amount` to change the price: it writes `amount_minor` and `currency` together.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'personal_payment_id' => PersonalPayment::factory(),
            'amount' => Money::of(29900, 'SEK'),
            'interval' => PaymentInterval::Month,
            'valid_from' => '2026-08-01',
        ];
    }
}
