<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * What the bank reported for a part in a month, the link from a cost item (the Loan line) to the mortgage, and the mark on
     * a month line that its planned amount came from the mortgage. The database keeps the rules the API validates: a month is a
     * first of a month, an amount is within 0 to 1e12 minor units. A mortgage has at most one linked item, since two would
     * count the same payment twice. The link is `nullOnDelete` only as a backstop: no route deletes a mortgage.
     */
    public function up(): void
    {
        Schema::create('mortgage_actuals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mortgage_part_id')->constrained('mortgage_parts')->cascadeOnDelete();
            $table->date('month');
            $table->bigInteger('interest_minor');
            $table->bigInteger('amortisation_minor');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['mortgage_part_id', 'month']);
        });

        DB::statement("ALTER TABLE mortgage_actuals ADD CONSTRAINT mortgage_actuals_month_first_of_month CHECK (EXTRACT(DAY FROM month) = 1 AND month >= DATE '1900-01-01' AND month <= DATE '2100-12-31')");
        DB::statement('ALTER TABLE mortgage_actuals ADD CONSTRAINT mortgage_actuals_amounts_in_range CHECK (interest_minor >= 0 AND interest_minor <= 1000000000000 AND amortisation_minor >= 0 AND amortisation_minor <= 1000000000000)');

        Schema::table('cost_items', function (Blueprint $table): void {
            $table->foreignId('mortgage_id')->nullable()->unique()->constrained('mortgages')->nullOnDelete();
        });

        Schema::table('cost_month_lines', function (Blueprint $table): void {
            $table->boolean('planned_from_mortgage')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cost_month_lines', function (Blueprint $table): void {
            $table->dropColumn('planned_from_mortgage');
        });

        Schema::table('cost_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('mortgage_id');
        });

        Schema::dropIfExists('mortgage_actuals');
    }
};
