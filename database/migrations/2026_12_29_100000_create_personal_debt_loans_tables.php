<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. The new tables belong to a person and none to the household. The debts there are stay as they are.
     */
    public function up(): void
    {
        Schema::table('personal_debts', function (Blueprint $table): void {
            // The collected debt it became part of. Checked at the commit, as a person's debts all go in one statement.
            $table->foreignUuid('moved_to_id')->nullable()->index()->constrained('personal_debts')->noActionOnDelete()->deferrable()->initiallyImmediate(false);
            // The first month it is part of that one.
            $table->date('moved_from')->nullable();
        });

        $this->allow("'card', 'student', 'instalment', 'loan', 'collected'", "'same', 'straight', 'full', 'lowest', 'minimum'");
        DB::statement('ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_move_is_whole CHECK (num_nonnulls(moved_to_id, moved_from) <> 1)');
        DB::statement('ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_moved_from_first_of_month CHECK (moved_from IS NULL OR EXTRACT(DAY FROM moved_from) = 1)');
        DB::statement("ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_collected_not_moved CHECK (moved_to_id IS NULL OR kind <> 'collected')");
        DB::statement('ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_not_moved_to_itself CHECK (moved_to_id <> id)');

        // The loans of a collected debt, which has no balances or rates of its own.
        Schema::create('personal_debt_loans', function (Blueprint $table): void {
            // Given out by the API, so not from a sequence: its gaps would tell how many rows others made.
            $table->uuid('id')->primary();
            $table->foreignUuid('personal_debt_id')->index()->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            // The order they were added in, which decides between loans at the same rate.
            $table->unsignedSmallInteger('position');
            // Whether it was a debt of its own before, which moved in when the loan started.
            $table->boolean('came_with_move')->default(false);
            $table->timestamps();
        });

        // What was owed on a loan before the payment of a month.
        Schema::create('personal_debt_loan_balances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('loan_id')->constrained('personal_debt_loans')->cascadeOnDelete();
            $table->date('month');
            $table->bigInteger('balance_minor');
            $table->timestamps();

            $table->unique(['loan_id', 'month']);
        });

        DB::statement('ALTER TABLE personal_debt_loan_balances ADD CONSTRAINT personal_debt_loan_balances_first_of_month CHECK (EXTRACT(DAY FROM month) = 1)');
        DB::statement('ALTER TABLE personal_debt_loan_balances ADD CONSTRAINT personal_debt_loan_balances_balance_not_negative CHECK (balance_minor >= 0)');

        // The yearly interest and the least that is paid each month, from a month on. A change adds a row.
        Schema::create('personal_debt_loan_terms', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('loan_id')->constrained('personal_debt_loans')->cascadeOnDelete();
            $table->date('valid_from');
            $table->decimal('percent', 7, 4);
            // 0 for none.
            $table->bigInteger('minimum_minor');
            $table->timestamps();

            $table->unique(['loan_id', 'valid_from']);
        });

        DB::statement('ALTER TABLE personal_debt_loan_terms ADD CONSTRAINT personal_debt_loan_terms_valid_from_first_of_month CHECK (EXTRACT(DAY FROM valid_from) = 1)');
        DB::statement('ALTER TABLE personal_debt_loan_terms ADD CONSTRAINT personal_debt_loan_terms_percent_in_range CHECK (percent BETWEEN 0 AND 100)');
        DB::statement('ALTER TABLE personal_debt_loan_terms ADD CONSTRAINT personal_debt_loan_terms_minimum_not_negative CHECK (minimum_minor >= 0)');
    }

    /**
     * Reverse the migrations. Collected debts go with their lines, as nothing without the loans can tell what they are, and a
     * debt that moved into one is what it was before.
     */
    public function down(): void
    {
        DB::table('personal_debts')->whereNotNull('moved_to_id')->update(['moved_to_id' => null, 'moved_from' => null]);
        $collected = DB::table('personal_debts')->where('kind', 'collected')->select('id');
        DB::table('personal_month_lines')->whereIn('personal_debt_id', $collected)->delete();
        DB::table('personal_debts')->where('kind', 'collected')->delete();
        // A table with checks that wait for the commit cannot be altered.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        Schema::dropIfExists('personal_debt_loan_terms');
        Schema::dropIfExists('personal_debt_loan_balances');
        Schema::dropIfExists('personal_debt_loans');

        DB::statement('ALTER TABLE personal_debts DROP CONSTRAINT personal_debts_move_is_whole');
        DB::statement('ALTER TABLE personal_debts DROP CONSTRAINT personal_debts_moved_from_first_of_month');
        DB::statement('ALTER TABLE personal_debts DROP CONSTRAINT personal_debts_collected_not_moved');
        DB::statement('ALTER TABLE personal_debts DROP CONSTRAINT personal_debts_not_moved_to_itself');
        $this->allow("'card', 'student', 'instalment', 'loan'", "'same', 'straight', 'full', 'lowest'");

        Schema::table('personal_debts', function (Blueprint $table): void {
            $table->dropColumn(['moved_to_id', 'moved_from']);
        });
    }

    /**
     * @param  string  $kinds  of debts, as a list in SQL
     * @param  string  $ways  of paying, as a list in SQL
     */
    private function allow(string $kinds, string $ways): void
    {
        DB::statement('ALTER TABLE personal_debts DROP CONSTRAINT personal_debts_kind_known');
        DB::statement("ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_kind_known CHECK (kind IN ({$kinds}))");
        DB::statement('ALTER TABLE personal_debt_plans DROP CONSTRAINT personal_debt_plans_way_known');
        DB::statement("ALTER TABLE personal_debt_plans ADD CONSTRAINT personal_debt_plans_way_known CHECK (way IN ({$ways}))");
    }
};
