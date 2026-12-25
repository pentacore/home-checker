<?php

declare(strict_types=1);

namespace App\Categories;

use App\Households\Household;

/**
 * The categories every household starts with. Fixed Swedish names, never translated, as the names of the cost groups are.
 */
final class DefaultCategories
{
    /**
     * In list order.
     *
     * @var list<string>
     */
    public const array NAMES = ['Boende', 'Mat', 'Transport', 'Hälsa', 'Kläder', 'Nöjen', 'Abonnemang', 'Skulder', 'Övrigt'];

    /** The key of the category debts start with. */
    public const string DEBTS = 'debts';

    /**
     * The keys of those the application looks for itself, by name.
     *
     * @var array<string, string>
     */
    private const array KEYS = ['Skulder' => self::DEBTS];

    /**
     * Creates the default categories, only when the household has none, a removed one included.
     */
    public static function seed(Household $household): void
    {
        if ($household->categories()->exists()) {
            return;
        }

        foreach (self::NAMES as $position => $name) {
            $household->categories()->create(['name' => $name, 'key' => self::KEYS[$name] ?? null, 'sort_order' => $position + 1]);
        }
    }
}
