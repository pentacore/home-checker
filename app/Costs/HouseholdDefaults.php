<?php

declare(strict_types=1);

namespace App\Costs;

use App\Categories\DefaultCategories;
use App\Households\Household;

/**
 * What a new household starts with.
 */
final class HouseholdDefaults
{
    /**
     * The name of the last default group, and of the group a one-off line without a group is listed under. A fixed
     * Swedish name, never translated: group names are snapshots kept on the lines, and members of one household may
     * use different languages.
     */
    public const string FALLBACK_GROUP = 'Övrigt';

    /**
     * The groups a household starts with, in order, and the rule each splits by.
     *
     * @var array<string, SplitRule>
     */
    public const array GROUPS = [
        'Boende' => SplitRule::IncomeShare,
        'Lån' => SplitRule::IncomeShare,
        'El & vatten' => SplitRule::Equal,
        self::FALLBACK_GROUP => SplitRule::Equal,
    ];

    /**
     * Creates the default categories and cost groups, each only when the household has none.
     */
    public static function seed(Household $household): void
    {
        DefaultCategories::seed($household);

        if ($household->costGroups()->exists()) {
            return;
        }

        $order = 0;
        foreach (self::GROUPS as $name => $rule) {
            $household->costGroups()->create(['name' => $name, 'sort_order' => ++$order, 'default_split_rule' => $rule]);
        }
    }
}
