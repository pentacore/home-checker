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
     * One property and one mortgage per household. The money of a mortgage is in the household's base currency, which is
     * why a part and a term hold no currency column. The database keeps the rules the API validates: a month starts on
     * the first, an amount is not negative and is capped at 1e12 minor units, a rate is a percentage.
     */
    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->unique()->constrained('households')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('property_valuations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('property_id')->constrained('properties')->cascadeOnDelete();
            $table->date('valued_on');
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('kind');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['property_id', 'valued_on', 'kind']);
        });

        Schema::create('mortgages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->unique()->constrained('households')->cascadeOnDelete();
            $table->string('name');
            $table->boolean('exempt_from_requirement')->default(false);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('mortgage_parts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mortgage_id')->constrained('mortgages')->cascadeOnDelete();
            $table->string('name');
            $table->date('opening_month');
            $table->bigInteger('opening_balance_minor');
            $table->string('rate_type');
            $table->date('rate_binding_ends_on')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['mortgage_id', 'name']);
        });

        Schema::create('mortgage_part_terms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('mortgage_part_id')->constrained('mortgage_parts')->cascadeOnDelete();
            $table->date('valid_from');
            $table->decimal('rate', 7, 4);
            $table->bigInteger('monthly_amortisation_minor');
            $table->timestamps();

            $table->unique(['mortgage_part_id', 'valid_from']);
        });

        DB::statement('ALTER TABLE property_valuations ADD CONSTRAINT property_valuations_amount_in_range CHECK (amount_minor > 0 AND amount_minor <= 1000000000000)');
        DB::statement('ALTER TABLE mortgage_parts ADD CONSTRAINT mortgage_parts_opening_month_first_of_month CHECK (EXTRACT(DAY FROM opening_month) = 1)');
        DB::statement('ALTER TABLE mortgage_parts ADD CONSTRAINT mortgage_parts_opening_balance_in_range CHECK (opening_balance_minor >= 0 AND opening_balance_minor <= 1000000000000)');
        DB::statement("ALTER TABLE mortgage_parts ADD CONSTRAINT mortgage_parts_binding_only_when_fixed CHECK (rate_binding_ends_on IS NULL OR rate_type = 'fixed')");
        DB::statement('ALTER TABLE mortgage_part_terms ADD CONSTRAINT mortgage_part_terms_valid_from_first_of_month CHECK (EXTRACT(DAY FROM valid_from) = 1)');
        DB::statement('ALTER TABLE mortgage_part_terms ADD CONSTRAINT mortgage_part_terms_rate_is_a_percentage CHECK (rate >= 0 AND rate <= 100)');
        DB::statement('ALTER TABLE mortgage_part_terms ADD CONSTRAINT mortgage_part_terms_amortisation_in_range CHECK (monthly_amortisation_minor >= 0 AND monthly_amortisation_minor <= 1000000000000)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mortgage_part_terms');
        Schema::dropIfExists('mortgage_parts');
        Schema::dropIfExists('mortgages');
        Schema::dropIfExists('property_valuations');
        Schema::dropIfExists('properties');
    }
};
