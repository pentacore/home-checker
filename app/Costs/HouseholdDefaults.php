<?php

declare(strict_types=1);

namespace App\Costs;

use App\Households\Household;

/**
 * What a new household starts with.
 */
final class HouseholdDefaults
{
    /**
     * The groups a household starts with, in order, and the rule each splits by.
     *
     * @var array<string, SplitRule>
     */
    public const array GROUPS = [
        'Boende' => SplitRule::IncomeShare,
        'Lån' => SplitRule::IncomeShare,
        'El & vatten' => SplitRule::Equal,
        'Övrigt' => SplitRule::Equal,
    ];

    /**
     * Creates the default cost groups, only when the household has none.
     */
    public static function seed(Household $household): void
    {
        if ($household->costGroups()->exists()) {
            return;
        }

        $order = 0;
        foreach (self::GROUPS as $name => $rule) {
            $household->costGroups()->create(['name' => $name, 'sort_order' => ++$order, 'default_split_rule' => $rule]);
        }
    }
}
