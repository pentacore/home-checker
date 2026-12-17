<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Which cost item a supplier's invoices went to last time a person confirmed one, so the next invoice of that
        // supplier is suggested the same item. `supplier_key` is the normalised supplier name.
        Schema::create('supplier_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('supplier_key');
            $table->foreignId('cost_item_id')->constrained('cost_items')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['household_id', 'supplier_key']);
            $table->index('cost_item_id');
        });

        // The invoice a line's actual amount comes from, so a person can get from a line back to the PDF. The import
        // keeps its row if the line goes, and the line its amount if the import goes.
        Schema::table('cost_month_lines', function (Blueprint $table): void {
            $table->foreignId('invoice_import_id')->nullable()->constrained('invoice_imports')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cost_month_lines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('invoice_import_id');
        });

        Schema::dropIfExists('supplier_matches');
    }
};
