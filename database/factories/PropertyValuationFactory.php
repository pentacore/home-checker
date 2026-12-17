<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Mortgage\Property;
use App\Mortgage\PropertyValuation;
use App\Mortgage\ValuationKind;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PropertyValuation>
 */
class PropertyValuationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A revaluation of 4 500 000 kr. Give the property with `for($property, 'property')`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'property_id' => Property::factory(),
            'valued_on' => '2024-03-01',
            'amount_minor' => 450000000,
            'currency' => 'SEK',
            'kind' => ValuationKind::Revaluation,
            'note' => null,
        ];
    }
}
