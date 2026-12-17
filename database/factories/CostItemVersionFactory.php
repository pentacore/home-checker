<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\SplitRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CostItemVersion>
 */
class CostItemVersionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The amount and the currency follow the item: a utility item gets no amount, any other item 10 000 in its currency.
     * Give the item with `for($item, 'item')`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cost_item_id' => CostItem::factory(),
            'amount_minor' => fn (array $attributes): ?int => $this->item($attributes)->utility_kind === null ? 1_000_000 : null,
            'currency' => fn (array $attributes): string => $this->item($attributes)->currency,
            'split_rule' => SplitRule::IncomeShare,
            'valid_from' => '2026-08-01',
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function item(array $attributes): CostItem
    {
        return CostItem::query()->whereKey($attributes['cost_item_id'])->firstOrFail();
    }
}
