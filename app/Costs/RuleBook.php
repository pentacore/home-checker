<?php

declare(strict_types=1);

namespace App\Costs;

use App\Households\Household;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The household's recurring cost rules as they stood: which items make a line in a month and which version of each is
 * in force. Built from two queries however many items there are; asking it questions queries nothing.
 */
final readonly class RuleBook
{
    /**
     * @param  Collection<int, CostItem>  $items  Every item of the household with its versions loaded, in name order.
     */
    private function __construct(private Collection $items) {}

    public static function forHousehold(Household $household): self
    {
        return new self(
            $household->costItems()->with('versions')->orderBy('name')->orderBy('id')->get(),
        );
    }

    /**
     * The version in force in a month: the latest one that starts on or before the first day of the month. Null before
     * the item's first version and after its `last_month`.
     */
    public function versionFor(CostItem $item, CarbonInterface $month): ?CostItemVersion
    {
        $first = CarbonImmutable::instance($month)->startOfMonth();

        if ($item->last_month instanceof CarbonImmutable && $first->greaterThan($item->last_month)) {
            return null;
        }

        $inForce = null;

        foreach ($item->versions as $version) {
            if ($version->valid_from->greaterThan($first)) {
                continue;
            }

            if (! $inForce instanceof CostItemVersion || $version->valid_from->greaterThan($inForce->valid_from)) {
                $inForce = $version;
            }
        }

        return $inForce;
    }

    /**
     * The mortgage a cost of the household is linked to, if one is.
     */
    public function linkedMortgageId(): ?int
    {
        foreach ($this->items as $item) {
            if ($item->mortgage_id !== null && $item->utility_kind === null) {
                return $item->mortgage_id;
            }
        }

        return null;
    }

    /**
     * The items that make a line in a month, in name order.
     *
     * @return list<CostItem>
     */
    public function itemsActiveIn(CarbonInterface $month): array
    {
        return array_values(
            $this->items->filter(fn (CostItem $item): bool => $this->versionFor($item, $month) instanceof CostItemVersion)->all(),
        );
    }
}
