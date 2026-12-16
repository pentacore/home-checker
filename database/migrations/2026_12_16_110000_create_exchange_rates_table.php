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
        // One row per requested day and pair. `date` is the day somebody asked for;
        // `source_date` is the day the provider's rate belongs to (a Saturday request
        // is answered with Friday's rate).
        Schema::create('exchange_rates', function (Blueprint $table): void {
            $table->id();
            $table->date('date');
            $table->char('base', 3);
            $table->char('quote', 3);
            $table->decimal('rate', 18, 8);
            $table->date('source_date');
            $table->timestamps();

            $table->unique(['date', 'base', 'quote']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
