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
        Schema::create('utility_readings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cost_item_id')->constrained('cost_items')->cascadeOnDelete();
            $table->date('month');
            // The month's raw inputs (prices and usage as decimal strings), and the total computed from them when the
            // reading was saved: a later change of a calculator never rewrites it. `json` and not `jsonb`, which would
            // reorder the keys.
            $table->json('inputs');
            $table->bigInteger('total_minor');
            $table->char('currency', 3);
            $table->timestamps();

            $table->unique(['cost_item_id', 'month']);
        });

        // The rules the API validates, kept by the database too: a reading is for the first day of a month and a
        // total is never negative.
        DB::statement('ALTER TABLE utility_readings ADD CONSTRAINT utility_readings_month_first_of_month CHECK (EXTRACT(DAY FROM month) = 1)');
        DB::statement('ALTER TABLE utility_readings ADD CONSTRAINT utility_readings_total_not_negative CHECK (total_minor >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('utility_readings');
    }
};
