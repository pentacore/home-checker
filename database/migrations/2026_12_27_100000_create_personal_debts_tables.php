<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. These tables belong to a person and none to the household.
     */
    public function up(): void
    {
        Schema::create('personal_debts', function (Blueprint $table): void {
            // Given out by the API, so not from a sequence: its gaps would tell how many rows others made.
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('kind');
            // Of every amount entered about the debt.
            $table->char('currency', 3);
            $table->string('comment', 500)->nullable();
            // Seen by those the person shares picked payments with.
            $table->boolean('shared')->default(false);
            // The first month a card is no longer used.
            $table->date('ended_from')->nullable();
            $table->timestamps();
        });

        DB::statement("ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_kind_known CHECK (kind IN ('card', 'student', 'instalment', 'loan'))");
        DB::statement("ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_card_not_shared CHECK (NOT (kind = 'card' AND shared))");
        DB::statement("ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_only_card_ends CHECK (ended_from IS NULL OR kind = 'card')");
        DB::statement('ALTER TABLE personal_debts ADD CONSTRAINT personal_debts_ended_from_first_of_month CHECK (ended_from IS NULL OR EXTRACT(DAY FROM ended_from) = 1)');

        // What was owed before the payment of a month.
        Schema::create('personal_debt_balances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('personal_debt_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->bigInteger('balance_minor');
            $table->timestamps();

            $table->unique(['personal_debt_id', 'month']);
        });

        DB::statement('ALTER TABLE personal_debt_balances ADD CONSTRAINT personal_debt_balances_first_of_month CHECK (EXTRACT(DAY FROM month) = 1)');
        DB::statement('ALTER TABLE personal_debt_balances ADD CONSTRAINT personal_debt_balances_balance_not_negative CHECK (balance_minor >= 0)');

        // The yearly interest and the fee per payment, from a month on. A change adds a row.
        Schema::create('personal_debt_rates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('personal_debt_id')->constrained()->cascadeOnDelete();
            $table->date('valid_from');
            $table->decimal('percent', 7, 4);
            $table->bigInteger('fee_minor');
            $table->timestamps();

            $table->unique(['personal_debt_id', 'valid_from']);
        });

        DB::statement('ALTER TABLE personal_debt_rates ADD CONSTRAINT personal_debt_rates_valid_from_first_of_month CHECK (EXTRACT(DAY FROM valid_from) = 1)');
        DB::statement('ALTER TABLE personal_debt_rates ADD CONSTRAINT personal_debt_rates_percent_in_range CHECK (percent BETWEEN 0 AND 100)');
        DB::statement('ALTER TABLE personal_debt_rates ADD CONSTRAINT personal_debt_rates_fee_not_negative CHECK (fee_minor >= 0)');

        // How the debt is paid, from a month on. A change adds a row.
        Schema::create('personal_debt_plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('personal_debt_id')->constrained()->cascadeOnDelete();
            $table->date('valid_from');
            $table->string('way');
            // The payment, the amortisation or the least of a card's bill, by the way.
            $table->bigInteger('amount_minor');
            // Of a card's bill.
            $table->decimal('percent', 5, 2)->nullable();
            $table->string('interval');
            // The first due month; the others follow by the interval.
            $table->date('due_from');
            // The new purchases expected on a card each month.
            $table->bigInteger('purchases_minor');
            $table->timestamps();

            $table->unique(['personal_debt_id', 'valid_from']);
        });

        DB::statement('ALTER TABLE personal_debt_plans ADD CONSTRAINT personal_debt_plans_valid_from_first_of_month CHECK (EXTRACT(DAY FROM valid_from) = 1)');
        DB::statement("ALTER TABLE personal_debt_plans ADD CONSTRAINT personal_debt_plans_way_known CHECK (way IN ('same', 'straight', 'full', 'lowest'))");
        DB::statement('ALTER TABLE personal_debt_plans ADD CONSTRAINT personal_debt_plans_amounts_not_negative CHECK (amount_minor >= 0 AND purchases_minor >= 0)');
        DB::statement("ALTER TABLE personal_debt_plans ADD CONSTRAINT personal_debt_plans_percent_only_for_lowest CHECK ((percent IS NOT NULL) = (way = 'lowest'))");
        DB::statement('ALTER TABLE personal_debt_plans ADD CONSTRAINT personal_debt_plans_percent_in_range CHECK (percent IS NULL OR percent BETWEEN 0 AND 100)');
        DB::statement("ALTER TABLE personal_debt_plans ADD CONSTRAINT personal_debt_plans_interval_known CHECK (\"interval\" IN ('month', 'quarter'))");
        DB::statement('ALTER TABLE personal_debt_plans ADD CONSTRAINT personal_debt_plans_due_from_first_of_month CHECK (EXTRACT(DAY FROM due_from) = 1)');
        DB::statement('ALTER TABLE personal_debt_plans ADD CONSTRAINT personal_debt_plans_due_from_not_before CHECK (due_from >= valid_from)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('personal_debt_plans');
        Schema::dropIfExists('personal_debt_rates');
        Schema::dropIfExists('personal_debt_balances');
        Schema::dropIfExists('personal_debts');
    }
};
