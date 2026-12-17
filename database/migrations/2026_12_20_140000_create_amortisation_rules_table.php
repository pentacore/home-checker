<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The rule generations every household starts with: the day each begins, where it comes from and its bands as an LTV
     * edge and the percent required above it. A copy of `AmortisationRuleDefaults::GENERATIONS`, so this migration keeps
     * working when the application's defaults change.
     *
     * @var list<array{valid_from: string, source: string, bands: list<array{string, string}>}>
     */
    private const array GENERATIONS = [
        ['valid_from' => '2016-06-01', 'source' => 'FFFS 2016:16', 'bands' => [['0.00', '0.00'], ['50.00', '1.00'], ['70.00', '2.00']]],
        ['valid_from' => '2026-04-01', 'source' => 'Lag (2026:226) 7 §', 'bands' => [['0.00', '0.00'], ['50.00', '1.00'], ['70.00', '2.00']]],
    ];

    /**
     * Run the migrations.
     *
     * The amortisation requirement as data: effective-dated rows (a generation is every row with the latest `valid_from` on or
     * before a day), each an LTV edge and the percent of the highest credit required above it. The database keeps the rules the
     * API validates: a real date from 1900 to 2100, an edge and a percent from 0 to 100. Every existing household gets both
     * generations of the law; a raw insert, not audited, since a migration has no request.
     */
    public function up(): void
    {
        Schema::create('amortisation_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->date('valid_from');
            $table->decimal('ltv_over_percent', 5, 2);
            $table->decimal('required_percent', 5, 2);
            $table->string('source');
            $table->timestamps();

            $table->unique(['household_id', 'valid_from', 'ltv_over_percent']);
        });

        DB::statement("ALTER TABLE amortisation_rules ADD CONSTRAINT amortisation_rules_valid_from_in_range CHECK (valid_from >= DATE '1900-01-01' AND valid_from <= DATE '2100-12-31')");
        DB::statement('ALTER TABLE amortisation_rules ADD CONSTRAINT amortisation_rules_percents_in_range CHECK (ltv_over_percent >= 0 AND ltv_over_percent <= 100 AND required_percent >= 0 AND required_percent <= 100)');

        $now = now();

        foreach (DB::table('households')->orderBy('id')->pluck('id') as $householdId) {
            foreach (self::GENERATIONS as $generation) {
                foreach ($generation['bands'] as [$edge, $percent]) {
                    DB::table('amortisation_rules')->insert([
                        'household_id' => $householdId,
                        'valid_from' => $generation['valid_from'],
                        'ltv_over_percent' => $edge,
                        'required_percent' => $percent,
                        'source' => $generation['source'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('amortisation_rules');
    }
};
