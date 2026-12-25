<?php

declare(strict_types=1);

use App\Categories\Category;
use App\Categories\DefaultCategories;
use App\Households\Household;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What can have a category.
     *
     * @var list<string>
     */
    private const array LABELLED = ['cost_items', 'cost_month_lines', 'ledger_entries'];

    /**
     * Run the migrations. Every household gets the default categories, and nothing there is gets one of them.
     */
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('name', 50);
            // The one the application looks for itself, whatever it is renamed to.
            $table->string('key')->nullable();
            $table->integer('sort_order')->default(0);
            // Set when it can no longer be chosen. The row stays, for what has it.
            $table->timestampTz('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['household_id', 'key']);
        });

        DB::statement('CREATE UNIQUE INDEX categories_household_id_name_unique ON categories (household_id, lower(name))');
        DB::statement("ALTER TABLE categories ADD CONSTRAINT categories_name_not_empty CHECK (name <> '')");

        foreach (self::LABELLED as $labelled) {
            Schema::table($labelled, function (Blueprint $table): void {
                // A category something has cannot be deleted. Deleting a household cascades to both tables in no given order, so
                // it is checked at the commit.
                $table->foreignId('category_id')->nullable()->index()->constrained()->noActionOnDelete()->deferrable()->initiallyImmediate(false);
            });
        }

        // The line of a cost has the category of the cost, as it is today.
        DB::statement('ALTER TABLE cost_month_lines ADD CONSTRAINT cost_month_lines_own_category_only_without_item CHECK (cost_item_id IS NULL OR category_id IS NULL)');

        // Without events: nobody did this, so it is not in the history.
        Category::withoutEvents(function (): void {
            foreach (Household::query()->orderBy('id')->get() as $household) {
                DefaultCategories::seed($household);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE cost_month_lines DROP CONSTRAINT cost_month_lines_own_category_only_without_item');

        foreach (self::LABELLED as $labelled) {
            Schema::table($labelled, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('category_id');
            });
        }

        Schema::dropIfExists('categories');
    }
};
