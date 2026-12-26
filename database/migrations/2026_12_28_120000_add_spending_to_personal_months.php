<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. The ledger does not count in the months there are, where a dinner or a repayment may have been entered
     * as a line, and counts in every month opened after this.
     */
    public function up(): void
    {
        Schema::table('personal_months', function (Blueprint $table): void {
            $table->boolean('counts_ledger')->default(false);
            // Frozen when the month closes, and null while it is open and in those closed before this.
            $table->bigInteger('expenses_minor')->nullable();
            $table->bigInteger('moves_minor')->nullable();
        });

        DB::statement('ALTER TABLE personal_months ALTER COLUMN counts_ledger SET DEFAULT true');
        DB::statement(<<<'SQL'
            ALTER TABLE personal_months ADD CONSTRAINT personal_months_spending_frozen CHECK (
                (expenses_minor IS NULL) = (moves_minor IS NULL)
                AND (expenses_minor IS NULL OR (status = 'closed' AND expenses_minor >= 0))
            )
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE personal_months DROP CONSTRAINT personal_months_spending_frozen');

        Schema::table('personal_months', function (Blueprint $table): void {
            $table->dropColumn(['counts_ledger', 'expenses_minor', 'moves_minor']);
        });
    }
};
