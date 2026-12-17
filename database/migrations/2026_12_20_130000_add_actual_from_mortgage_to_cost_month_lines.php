<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Marks a line whose actual amount is the bank's sum for the month, set by the mortgage code and not typed by a person: only
     * such a line is moved, or given back to its plan, when the bank's figures change.
     */
    public function up(): void
    {
        Schema::table('cost_month_lines', function (Blueprint $table): void {
            $table->boolean('actual_from_mortgage')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cost_month_lines', function (Blueprint $table): void {
            $table->dropColumn('actual_from_mortgage');
        });
    }
};
