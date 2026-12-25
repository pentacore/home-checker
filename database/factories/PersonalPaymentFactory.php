<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Personal\PaymentDirection;
use App\Personal\PersonalPayment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalPayment>
 */
class PersonalPaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Money out without a price: every stored payment has one, so add it with `PersonalPaymentPriceFactory`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => 'Mobil',
            'direction' => PaymentDirection::Out,
            'comment' => null,
            'shared' => false,
            'last_month' => null,
        ];
    }
}
