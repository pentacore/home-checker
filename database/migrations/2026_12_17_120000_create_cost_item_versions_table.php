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
     */
    public function up(): void
    {
        Schema::create('cost_item_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cost_item_id')->constrained('cost_items')->cascadeOnDelete();
            // Null only for a utility item, whose amount is estimated from readings.
            $table->bigInteger('amount_minor')->nullable();
            $table->char('currency', 3);
            $table->string('split_rule');
            $table->date('valid_from');
            $table->timestamps();

            $table->unique(['cost_item_id', 'valid_from']);
        });

        // The rules the API validates, kept by the database too: a version starts on the first of a month and an
        // amount is never negative.
        DB::statement('ALTER TABLE cost_item_versions ADD CONSTRAINT cost_item_versions_valid_from_first_of_month CHECK (EXTRACT(DAY FROM valid_from) = 1)');
        DB::statement('ALTER TABLE cost_item_versions ADD CONSTRAINT cost_item_versions_amount_not_negative CHECK (amount_minor IS NULL OR amount_minor >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cost_item_versions');
    }
};
