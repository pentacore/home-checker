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
        // The payer is a user and a user belongs to a household, so the payer
        // constraint is added once both tables exist.
        Schema::create('households', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->char('base_currency', 3)->default('SEK');
            $table->unsignedBigInteger('payer_id')->nullable();
            $table->bigInteger('partner_rounding_minor')->default(10000);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('household_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->string('locale', 2)->default('sv');
        });

        Schema::table('households', function (Blueprint $table): void {
            $table->foreign('payer_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('contacts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('member_incomes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->date('valid_from');
            $table->timestamps();

            $table->unique(['user_id', 'valid_from']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('member_incomes');
        Schema::dropIfExists('contacts');

        Schema::table('households', function (Blueprint $table): void {
            $table->dropForeign(['payer_id']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('household_id');
            $table->dropColumn('locale');
        });

        Schema::dropIfExists('households');
    }
};
