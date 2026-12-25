<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Money\Money;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalMonthLine>
 */
class PersonalMonthLineFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Money out that belongs to the month alone. Set `planned` and `actual` to change the amounts: they write the currency too.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'personal_month_id' => PersonalMonth::factory(),
            'name' => 'Present',
            'direction' => PaymentDirection::Out,
            'interval' => PaymentInterval::Once,
            'planned' => Money::of(50000, 'SEK'),
            'sort_order' => 0,
        ];
    }

    /**
     * The ordinary payment of a debt, in its currency.
     */
    public function ofDebt(PersonalDebt $debt): static
    {
        return $this->state([
            'personal_debt_id' => $debt->id,
            'name' => $debt->name,
            'interval' => PaymentInterval::Month,
            'planned' => Money::of(100000, $debt->currency),
        ]);
    }
}
