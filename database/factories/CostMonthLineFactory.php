<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\CostMonthMember;
use App\Costs\LineSource;
use App\Costs\SplitRule;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CostMonthLine>
 */
class CostMonthLineFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A one-off line of 100 kr in the base currency, split in half, on the first of its month, with nothing converted
     * or frozen: give the month with `for($month, 'month')` and a cost with `forItem($item)`. The base amount follows
     * what the line counts, so give it too when the currency is not the base currency.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cost_month_id' => CostMonth::factory(),
            'cost_item_id' => null,
            'source' => LineSource::Manual,
            'item_name' => 'Line '.fake()->unique()->numberBetween(1, 1_000_000),
            'group_name' => 'Övrigt',
            'split_rule' => SplitRule::Equal,
            'currency' => 'SEK',
            'planned_minor' => 10000,
            'actual_minor' => null,
            'occurred_on' => fn (array $attributes): string => CostMonth::query()->whereKey($attributes['cost_month_id'])->firstOrFail()->month->toDateString(),
            'rate' => null,
            'rate_date' => null,
            'rate_overridden' => false,
            'base_minor' => fn (array $attributes): int => (int) ($attributes['actual_minor'] ?? $attributes['planned_minor']),
            'from_savings_minor' => 0,
            'note' => null,
            'sort_order' => 0,
        ];
    }

    /**
     * The line a recurring cost makes: its name, group and currency are the item's, and the source is the rules.
     */
    public function forItem(CostItem $item): static
    {
        return $this->state(fn (): array => [
            'cost_item_id' => $item->id,
            'source' => LineSource::Rule,
            'item_name' => $item->name,
            'group_name' => CostGroup::query()->whereKey($item->cost_group_id)->value('name'),
            'currency' => $item->currency,
            'split_rule' => SplitRule::IncomeShare,
        ]);
    }

    /**
     * The part a person was frozen at when the month closed; the month's only participant unless `$user` is given.
     */
    public function frozen(string $ratio, int $partMinor, ?User $user = null): static
    {
        return $this->afterCreating(function (CostMonthLine $line) use ($ratio, $partMinor, $user): void {
            $line->shares()->create([
                'user_id' => $user->id ?? CostMonthMember::query()->where('cost_month_id', $line->cost_month_id)->sole()->user_id,
                'ratio' => $ratio,
                'part_minor' => $partMinor,
            ]);
        });
    }
}
