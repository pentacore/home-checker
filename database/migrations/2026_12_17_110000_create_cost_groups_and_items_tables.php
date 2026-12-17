<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The groups every household starts with: name and split rule, in order. A copy of `HouseholdDefaults::GROUPS`, so
     * this migration keeps working when the application's defaults change.
     *
     * @var array<string, string>
     */
    private const array DEFAULT_GROUPS = [
        'Boende' => 'income_share',
        'Lån' => 'income_share',
        'El & vatten' => 'equal',
        'Övrigt' => 'equal',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('cost_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->integer('sort_order')->default(0);
            $table->string('default_split_rule');
            $table->timestamps();

            $table->unique(['household_id', 'name']);
        });

        Schema::create('cost_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cost_group_id')->constrained('cost_groups')->restrictOnDelete();
            $table->string('name');
            $table->char('currency', 3);
            $table->string('utility_kind')->nullable();
            $table->string('utility_unit')->nullable();
            $table->date('last_month')->nullable();
            $table->timestamps();

            $table->unique(['household_id', 'name']);
            $table->index('cost_group_id');
        });

        // The two rules the API validates, kept by the database too: `last_month` is the first day of a month, and
        // exactly a metered item has a unit.
        DB::statement('ALTER TABLE cost_items ADD CONSTRAINT cost_items_last_month_first_of_month CHECK (last_month IS NULL OR EXTRACT(DAY FROM last_month) = 1)');
        DB::statement("ALTER TABLE cost_items ADD CONSTRAINT cost_items_metered_has_unit CHECK ((utility_kind IS NOT DISTINCT FROM 'metered') = (utility_unit IS NOT NULL))");

        $now = now();
        foreach (DB::table('households')->orderBy('id')->pluck('id') as $householdId) {
            $order = 0;
            foreach (self::DEFAULT_GROUPS as $name => $rule) {
                DB::table('cost_groups')->insert([
                    'household_id' => $householdId,
                    'name' => $name,
                    'sort_order' => ++$order,
                    'default_split_rule' => $rule,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cost_items');
        Schema::dropIfExists('cost_groups');
    }
};
