<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. The lines there are stay as they are, with null in both columns.
     */
    public function up(): void
    {
        Schema::table('personal_month_lines', function (Blueprint $table): void {
            // A debt with lines cannot be deleted. Checked at the commit, as the key to the payment is and for the same reason.
            $table->foreignUuid('personal_debt_id')->nullable()->index()->constrained()->noActionOnDelete()->deferrable()->initiallyImmediate(false);
            // Frozen when the month closes: what is owed after the payment, in the currency of the line.
            $table->bigInteger('debt_left_minor')->nullable();

            $table->unique(['personal_month_id', 'personal_debt_id']);
        });

        DB::statement('ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_payment_or_debt CHECK (num_nonnulls(personal_payment_id, personal_debt_id) <= 1)');
        DB::statement('ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_debt_left_only_with_debt CHECK (debt_left_minor IS NULL OR personal_debt_id IS NOT NULL)');
        DB::statement('ALTER TABLE personal_month_lines DROP CONSTRAINT personal_month_lines_own_is_due');
        DB::statement('ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_own_is_due CHECK (due OR num_nonnulls(personal_payment_id, personal_debt_id) > 0)');
    }

    /**
     * Reverse the migrations. The lines of debts go, as they would be taken for lines of their own without the column.
     */
    public function down(): void
    {
        DB::table('personal_month_lines')->whereNotNull('personal_debt_id')->delete();

        DB::statement('ALTER TABLE personal_month_lines DROP CONSTRAINT personal_month_lines_own_is_due');
        DB::statement('ALTER TABLE personal_month_lines DROP CONSTRAINT personal_month_lines_payment_or_debt');
        DB::statement('ALTER TABLE personal_month_lines DROP CONSTRAINT personal_month_lines_debt_left_only_with_debt');

        Schema::table('personal_month_lines', function (Blueprint $table): void {
            $table->dropColumn(['personal_debt_id', 'debt_left_minor']);
        });

        DB::statement('ALTER TABLE personal_month_lines ADD CONSTRAINT personal_month_lines_own_is_due CHECK (due OR personal_payment_id IS NOT NULL)');
    }
};
