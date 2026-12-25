<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Households\Household;
use App\Ledger\LedgerEntry;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->migration = require database_path('migrations/2026_12_28_100000_create_categories_table.php');
    expect($this->migration)->toBeInstanceOf(Migration::class);

    foreach (['Home', 'Other'] as $name) {
        $household = Household::factory()->create(['name' => $name]);
        $payer = User::factory()->inHousehold($household)->create();
        $household->update(['payer_id' => $payer->id]);
        $item = CostItem::factory()->for($household)->for(CostGroup::factory()->for($household), 'group')->create();
        $month = CostMonth::factory()->for($household)->create(['payer_id' => $payer->id]);
        CostMonthLine::factory()->for($month, 'month')->forItem($item)->create();
        CostMonthLine::factory()->for($month, 'month')->create();
        LedgerEntry::factory()->for($household)->create(['payer_id' => $payer->id]);
    }
});

/**
 * Every row of every table there was before the categories.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function rowsBesidesCategories(): array
{
    $tables = array_diff(Schema::getTableListing(schemaQualified: false), ['categories']);

    return collect($tables)->sort()->mapWithKeys(fn (string $table): array => [
        $table => DB::table($table)->get()->map(fn (object $row): array => array_diff_key((array) $row, ['category_id' => true]))->sortBy(fn (array $row): string => (string) json_encode($row))->values()->all(),
    ])->all();
}

it('gives every household nine categories and changes nothing else, down and up again', function (): void {
    // The rows of the arrangement are not committed, so the keys to a category still wait for their check.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    // The latest first: what refers to the categories since then goes before them.
    (require database_path('migrations/2026_12_28_110000_create_personal_expenses_tables.php'))->down();
    $this->migration->down();
    $before = rowsBesidesCategories();

    expect(Schema::hasTable('categories'))->toBeFalse()
        ->and(Schema::hasColumn('cost_items', 'category_id'))->toBeFalse()
        ->and($before['audits'])->not->toBe([]);

    foreach ([1, 2] as $time) {
        $this->migration->up();

        foreach (Household::query()->get() as $household) {
            expect(DB::table('categories')->where('household_id', $household->id)->orderBy('sort_order')->pluck('key', 'name')->all())
                ->toBe(['Boende' => null, 'Mat' => null, 'Transport' => null, 'Hälsa' => null, 'Kläder' => null, 'Nöjen' => null, 'Abonnemang' => null, 'Skulder' => 'debts', 'Övrigt' => null]);
        }

        expect(rowsBesidesCategories())->toBe($before);

        foreach (['cost_items', 'cost_month_lines', 'ledger_entries'] as $table) {
            expect(DB::table($table)->whereNotNull('category_id')->count())->toBe(0);
        }

        if ($time === 1) {
            $this->migration->down();

            expect(rowsBesidesCategories())->toBe($before);
        }
    }
});

it('keeps in the database what the rules say', function (Closure $break, string $constraint): void {
    $category = Category::factory()->create(['name' => 'Övrigt', 'key' => 'debts']);

    expect(fn () => DB::transaction(fn () => $break($category)))->toThrow(QueryException::class, $constraint);
})->with([
    'the same name in another case' => [fn (Category $category) => Category::factory()->for($category->household)->create(['name' => 'övrigt']), 'categories_household_id_name_unique'],
    'the same key' => [fn (Category $category) => Category::factory()->for($category->household)->create(['key' => 'debts']), 'categories_household_id_key_unique'],
    'no name' => [fn (Category $category) => $category->update(['name' => '']), 'categories_name_not_empty'],
    'a line of a cost with a category of its own' => [
        fn (Category $category) => CostMonthLine::query()->whereNotNull('cost_item_id')->firstOrFail()->update(['category_id' => $category->id]),
        'cost_month_lines_own_category_only_without_item',
    ],
    'a category deleted while a cost has it' => [
        function (Category $category): void {
            CostItem::query()->firstOrFail()->update(['category_id' => $category->id]);
            $category->delete();
            // The key is checked at the commit, which the transaction of the test never reaches.
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        },
        'cost_items_category_id_foreign',
    ],
]);

it('goes with its household, also when a line and an entry have it', function (): void {
    // Without a trail, which would keep the household.
    $id = DB::transaction(fn (): int => Household::withoutEvents(function (): int {
        $household = Household::factory()->create();
        $payer = User::factory()->create();
        $category = Category::factory()->for($household)->create();
        $month = CostMonth::factory()->for($household)->create(['payer_id' => $payer->id]);
        CostMonthLine::factory()->for($month, 'month')->create(['category_id' => $category->id]);
        LedgerEntry::factory()->for($household)->create(['payer_id' => $payer->id, 'category_id' => $category->id]);

        return $household->id;
    }));
    DB::table('households')->where('id', $id)->delete();
    // What the commit would check.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect(DB::table('categories')->where('household_id', $id)->exists())->toBeFalse();
});
