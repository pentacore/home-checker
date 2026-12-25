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
        Schema::create('personal_payments', function (Blueprint $table): void {
            // Given out by the API, so not from a sequence: its gaps would tell how many rows others made.
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('direction');
            $table->string('comment', 500)->nullable();
            // Seen by those the person shares picked payments with.
            $table->boolean('shared')->default(false);
            $table->date('last_month')->nullable();
            $table->timestamps();
        });

        DB::statement("ALTER TABLE personal_payments ADD CONSTRAINT personal_payments_direction_known CHECK (direction IN ('in', 'out'))");
        DB::statement('ALTER TABLE personal_payments ADD CONSTRAINT personal_payments_last_month_first_of_month CHECK (last_month IS NULL OR EXTRACT(DAY FROM last_month) = 1)');
        DB::statement("ALTER TABLE personal_payments ADD CONSTRAINT personal_payments_money_in_not_shared CHECK (NOT (direction = 'in' AND shared))");

        // What a payment costs and how often it is paid, from a month on. A change adds a row.
        Schema::create('personal_payment_prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('personal_payment_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('interval');
            $table->date('valid_from');
            $table->timestamps();

            $table->unique(['personal_payment_id', 'valid_from']);
        });

        DB::statement('ALTER TABLE personal_payment_prices ADD CONSTRAINT personal_payment_prices_amount_not_negative CHECK (amount_minor >= 0)');
        DB::statement("ALTER TABLE personal_payment_prices ADD CONSTRAINT personal_payment_prices_interval_known CHECK (\"interval\" IN ('month', 'quarter', 'half_year', 'year', 'once'))");
        DB::statement('ALTER TABLE personal_payment_prices ADD CONSTRAINT personal_payment_prices_valid_from_first_of_month CHECK (EXTRACT(DAY FROM valid_from) = 1)');

        // What a person is paid after tax, from a month on. The household's split goes by member_incomes and never by this.
        Schema::create('personal_pays', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('valid_from');
            $table->timestamps();

            $table->unique(['user_id', 'valid_from']);
        });

        DB::statement('ALTER TABLE personal_pays ADD CONSTRAINT personal_pays_amount_not_negative CHECK (amount_minor >= 0)');
        DB::statement('ALTER TABLE personal_pays ADD CONSTRAINT personal_pays_valid_from_first_of_month CHECK (EXTRACT(DAY FROM valid_from) = 1)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('personal_pays');
        Schema::dropIfExists('personal_payment_prices');
        Schema::dropIfExists('personal_payments');
    }
};
