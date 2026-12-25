<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ForeignIdColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What can have a category besides the expenses.
     *
     * @var list<string>
     */
    private const array LABELLED = ['personal_payments', 'personal_debts', 'personal_month_lines'];

    /**
     * Run the migrations. The new tables belong to a person and none to the household. Every debt there is gets the category
     * of debts, and nothing else gets one.
     */
    public function up(): void
    {
        Schema::create('personal_expenses', function (Blueprint $table): void {
            // Given out by the API, so not from a sequence: its gaps would tell how many rows others made.
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('spent_on');
            $table->string('description', 100);
            // In the currency it was paid in, and in the household's base currency at `rate`.
            $table->bigInteger('total_minor');
            $table->char('currency', 3);
            // Units of the base currency per unit of `currency`; null when the expense is in the base currency.
            $table->decimal('rate', 18, 8)->nullable();
            $table->date('rate_date')->nullable();
            $table->boolean('rate_overridden')->default(false);
            $table->bigInteger('base_minor');
            $this->category($table);
            $this->card($table)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'spent_on']);
        });

        DB::statement("ALTER TABLE personal_expenses ADD CONSTRAINT personal_expenses_description_not_empty CHECK (description <> '')");
        DB::statement('ALTER TABLE personal_expenses ADD CONSTRAINT personal_expenses_amounts_positive CHECK (total_minor > 0 AND base_minor > 0)');
        DB::statement('ALTER TABLE personal_expenses ADD CONSTRAINT personal_expenses_rate_complete CHECK ((rate IS NULL) = (rate_date IS NULL))');
        DB::statement('ALTER TABLE personal_expenses ADD CONSTRAINT personal_expenses_override_with_rate CHECK (NOT rate_overridden OR rate IS NOT NULL)');

        // Which card paid an entry of the ledger: known to its payer alone.
        Schema::create('personal_card_marks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ledger_entry_id')->index()->constrained()->cascadeOnDelete();
            $this->card($table);
            $table->timestamps();

            $table->unique(['user_id', 'ledger_entry_id']);
        });

        foreach (self::LABELLED as $labelled) {
            Schema::table($labelled, function (Blueprint $table): void {
                $this->category($table);
            });
        }

        // The line of a payment or a debt has the category of that, as it is today.
        DB::statement('ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_own_category_only CHECK (category_id IS NULL OR num_nonnulls(personal_payment_id, personal_debt_id) = 0)');

        // Last, so that no table is altered after its rows are.
        DB::statement(<<<'SQL'
            UPDATE personal_debts SET category_id = categories.id
            FROM users JOIN categories ON categories.household_id = users.household_id AND categories.key = 'debts'
            WHERE users.id = personal_debts.user_id
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE personal_month_lines DROP CONSTRAINT personal_month_lines_own_category_only');

        foreach (self::LABELLED as $labelled) {
            Schema::table($labelled, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('category_id');
            });
        }

        Schema::dropIfExists('personal_card_marks');
        Schema::dropIfExists('personal_expenses');
    }

    /**
     * A category only goes with its household, and a person's own rows outlive that.
     */
    private function category(Blueprint $table): void
    {
        $table->foreignId('category_id')->nullable()->index()->constrained()->nullOnDelete();
    }

    /**
     * A card with purchases cannot be deleted. Deleting a person cascades to both tables in no given order, so it is checked at
     * the commit.
     */
    private function card(Blueprint $table): ForeignIdColumnDefinition
    {
        $column = $table->foreignUuid('personal_debt_id')->index();
        $column->constrained()->noActionOnDelete()->deferrable()->initiallyImmediate(false);

        return $column;
    }
};
