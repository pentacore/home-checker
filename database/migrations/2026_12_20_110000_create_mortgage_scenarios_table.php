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
     * A scenario is a named list of what-if assumptions over the mortgage's real terms. The mortgage has exactly one
     * baseline scenario, which the database keeps (a partial unique index); a mortgage made before this table existed
     * gets its baseline here, written straight to the table because a migration has no request to audit it for.
     */
    public function up(): void
    {
        Schema::create('mortgage_scenarios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mortgage_id')->constrained('mortgages')->cascadeOnDelete();
            $table->string('name');
            $table->boolean('is_baseline')->default(false);
            $table->jsonb('assumptions')->default('[]');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['mortgage_id', 'name']);
        });

        DB::statement('CREATE UNIQUE INDEX mortgage_scenarios_one_baseline_per_mortgage ON mortgage_scenarios (mortgage_id) WHERE is_baseline');
        DB::statement("ALTER TABLE mortgage_scenarios ADD CONSTRAINT mortgage_scenarios_assumptions_is_a_list CHECK (jsonb_typeof(assumptions) = 'array')");

        DB::statement("INSERT INTO mortgage_scenarios (mortgage_id, name, is_baseline, assumptions, created_at, updated_at) SELECT id, 'Baseline', true, '[]', now(), now() FROM mortgages");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mortgage_scenarios');
    }
};
