<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\HouseholdDefaults;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('seeds four groups once', function (): void {
    $household = Household::factory()->create();
    $other = Household::factory()->create();

    HouseholdDefaults::seed($household);
    HouseholdDefaults::seed($household);

    $groups = CostGroup::query()->where('household_id', $household->id)->orderBy('sort_order')->get();

    expect($groups->pluck('name')->all())->toBe(['Boende', 'Lån', 'El & vatten', 'Övrigt'])
        ->and($groups->pluck('default_split_rule')->all())->toBe([SplitRule::IncomeShare, SplitRule::IncomeShare, SplitRule::Equal, SplitRule::Equal])
        ->and($groups->pluck('sort_order')->all())->toBe([1, 2, 3, 4])
        ->and(CostGroup::query()->where('household_id', $other->id)->count())->toBe(0);
});

it('does not seed a household that already has a group of its own', function (): void {
    $household = Household::factory()->create();
    CostGroup::factory()->for($household)->create(['name' => 'Bil']);

    HouseholdDefaults::seed($household);

    expect(CostGroup::query()->where('household_id', $household->id)->pluck('name')->all())->toBe(['Bil']);
});

it('is seeded for a household created by add-member', function (): void {
    $this->artisan('homechecker:add-member', ['name' => 'Sam', 'email' => 'sam@example.test'])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    $household = User::query()->where('email', 'sam@example.test')->firstOrFail()->household;

    expect(CostGroup::query()->where('household_id', $household->id)->orderBy('sort_order')->pluck('name')->all())->toBe(['Boende', 'Lån', 'El & vatten', 'Övrigt'])
        ->and(Audit::query()->where('auditable_type', 'cost_group')->where('household_id', $household->id)->where('channel', 'cli')->count())->toBe(4);

    // A second member joining the household does not seed again.
    $this->artisan('homechecker:add-member', ['name' => 'Alex', 'email' => 'alex@example.test', '--household' => $household->id])
        ->expectsQuestion('Password', 'correct-horse-battery')
        ->assertSuccessful();

    expect(CostGroup::query()->where('household_id', $household->id)->count())->toBe(4);
});

it('gives a household that already exists the four groups when the tables are created', function (): void {
    $household = Household::factory()->create();
    $other = Household::factory()->create();

    // Back to before the migration: the tables go (DDL is transactional here) and the migration runs again.
    Schema::drop('supplier_matches');
    Schema::drop('cost_month_line_shares');
    Schema::drop('cost_month_members');
    // The imports and the lines point at each other, so they go together.
    DB::statement('DROP TABLE invoice_imports, cost_month_lines');
    Schema::drop('cost_months');
    Schema::drop('utility_readings');
    Schema::drop('cost_item_versions');
    Schema::drop('cost_items');
    Schema::drop('cost_groups');
    (require database_path('migrations/2026_12_17_110000_create_cost_groups_and_items_tables.php'))->up();

    $groups = DB::table('cost_groups')->orderBy('household_id')->orderBy('sort_order')->get();

    expect($groups)->toHaveCount(8)
        ->and($groups->where('household_id', $household->id)->pluck('name')->values()->all())->toBe(['Boende', 'Lån', 'El & vatten', 'Övrigt'])
        ->and($groups->where('household_id', $other->id)->pluck('default_split_rule')->values()->all())->toBe(['income_share', 'income_share', 'equal', 'equal']);
});
