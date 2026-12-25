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
        Schema::create('personal_months', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->string('status');
            // The household's when the month opened. Every amount of this table is in it.
            $table->char('base_currency', 3);
            $table->bigInteger('pay_actual_minor')->nullable();
            $table->timestamp('closed_at')->nullable();
            // Frozen when the month closes, and null while it is open.
            $table->bigInteger('pay_minor')->nullable();
            $table->string('pay_source')->nullable();
            $table->string('household_state')->nullable();
            $table->bigInteger('household_minor')->nullable();
            $table->boolean('household_incomplete')->nullable();
            $table->bigInteger('left_minor')->nullable();
            $table->bigInteger('spread_minor')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'month']);
        });

        DB::statement('ALTER TABLE personal_months ADD CONSTRAINT personal_months_first_of_month CHECK (EXTRACT(DAY FROM month) = 1)');
        DB::statement("ALTER TABLE personal_months ADD CONSTRAINT personal_months_status_known CHECK (status IN ('open', 'closed'))");
        DB::statement('ALTER TABLE personal_months ADD CONSTRAINT personal_months_pay_actual_not_negative CHECK (pay_actual_minor IS NULL OR pay_actual_minor >= 0)');
        // The household's part is known in every closed month, as an amount or as none. The pay and both figures may be unknown.
        DB::statement(<<<'SQL'
            ALTER TABLE personal_months ADD CONSTRAINT personal_months_frozen_when_closed CHECK (
                CASE WHEN status = 'closed'
                    THEN num_nulls(closed_at, pay_source, household_state, household_incomplete) = 0
                        AND pay_source IN ('own', 'household', 'none')
                        AND (pay_minor IS NULL) = (pay_source = 'none')
                        AND household_state IN ('amount', 'no_part')
                        AND (household_minor IS NOT NULL) = (household_state = 'amount')
                        AND (left_minor IS NULL) = (spread_minor IS NULL)
                    ELSE num_nonnulls(closed_at, pay_minor, pay_source, household_state, household_minor, household_incomplete, left_minor, spread_minor) = 0
                END
            )
            SQL);

        Schema::create('personal_month_lines', function (Blueprint $table): void {
            // Given out by the API, so not from a sequence: its gaps would tell how many rows others made.
            $table->uuid('id')->primary();
            $table->foreignId('personal_month_id')->constrained()->cascadeOnDelete();
            // Null for a line that was added to the month by itself. A payment with lines cannot be deleted, but deleting a
            // person cascades to their payments before it reaches the lines of their months: so it is checked at the commit.
            $table->foreignUuid('personal_payment_id')->nullable()->index()->constrained()->noActionOnDelete()->deferrable()->initiallyImmediate(false);
            $table->string('name', 100);
            // The payment's own comment; `note` is about this month only.
            $table->string('payment_comment', 500)->nullable();
            $table->string('direction');
            $table->string('interval');
            $table->bigInteger('planned_minor');
            $table->char('currency', 3);
            // In the currency of the line, or in that of the household.
            $table->bigInteger('actual_minor')->nullable();
            $table->char('actual_currency', 3)->nullable();
            $table->string('note', 500)->nullable();
            // False for a line that is kept for what was typed on it, though its payment is not due that month any more.
            $table->boolean('due')->default(true);
            // Frozen when the month closes: what the line counts in the household's currency, and the rate when it had to be converted.
            $table->bigInteger('base_minor')->nullable();
            $table->decimal('rate', 18, 8)->nullable();
            $table->date('rate_date')->nullable();
            $table->unsignedInteger('sort_order');
            $table->timestamps();

            $table->unique(['personal_month_id', 'personal_payment_id']);
        });

        DB::statement("ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_direction_known CHECK (direction IN ('in', 'out'))");
        DB::statement("ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_interval_known CHECK (\"interval\" IN ('month', 'quarter', 'half_year', 'year', 'once'))");
        DB::statement('ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_amounts_not_negative CHECK (planned_minor >= 0 AND (actual_minor IS NULL OR actual_minor >= 0))');
        DB::statement('ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_actual_complete CHECK ((actual_minor IS NULL) = (actual_currency IS NULL))');
        DB::statement('ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_own_is_due CHECK (due OR personal_payment_id IS NOT NULL)');
        DB::statement('ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_rate_complete CHECK ((rate IS NULL) = (rate_date IS NULL))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('personal_month_lines');
        Schema::dropIfExists('personal_months');
    }
};
