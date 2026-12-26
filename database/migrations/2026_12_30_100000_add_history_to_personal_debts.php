<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. What the history of a debt cannot work out from the rest. The debts and loans there are count as old
     * ones that began to be followed, and nothing as borrowed.
     */
    public function up(): void
    {
        foreach (['personal_debts', 'personal_debt_loans'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                // Whether it was taken in its first month, and not only followed from then.
                $table->boolean('is_new')->default(false);
            });
        }

        foreach (['personal_debt_balances', 'personal_debt_loan_balances'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                // How much of the balance is new borrowing, by the person's own word.
                $table->bigInteger('borrowed_minor')->default(0);
            });

            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_borrowed_not_negative CHECK (borrowed_minor >= 0)");
        }

        // What was owed before the debt was followed. A table of its own, so that no month or forecast can count it.
        Schema::create('personal_debt_older_balances', function (Blueprint $table): void {
            // Given out by the API, so not from a sequence: its gaps would tell how many rows others made.
            $table->uuid('id')->primary();
            $table->foreignUuid('personal_debt_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->bigInteger('balance_minor');
            $table->timestamps();

            $table->unique(['personal_debt_id', 'month']);
        });

        DB::statement('ALTER TABLE personal_debt_older_balances ADD CONSTRAINT personal_debt_older_balances_first_of_month CHECK (EXTRACT(DAY FROM month) = 1)');
        DB::statement('ALTER TABLE personal_debt_older_balances ADD CONSTRAINT personal_debt_older_balances_balance_not_negative CHECK (balance_minor >= 0)');
    }

    /**
     * Reverse the migrations. Only what was entered for the history goes.
     */
    public function down(): void
    {
        Schema::dropIfExists('personal_debt_older_balances');

        foreach (['personal_debt_balances', 'personal_debt_loan_balances'] as $name) {
            // Its check goes with the column.
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('borrowed_minor');
            });
        }

        foreach (['personal_debts', 'personal_debt_loans'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('is_new');
            });
        }
    }
};
