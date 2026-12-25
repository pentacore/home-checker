<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. No row means that nothing is shared.
     */
    public function up(): void
    {
        Schema::create('personal_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->index()->constrained('users')->cascadeOnDelete();
            $table->string('level');
            $table->timestamps();

            $table->unique(['owner_id', 'recipient_id']);
        });

        DB::statement("ALTER TABLE personal_shares ADD CONSTRAINT personal_shares_level_known CHECK (level IN ('picked', 'all'))");
        DB::statement('ALTER TABLE personal_shares ADD CONSTRAINT personal_shares_not_with_oneself CHECK (owner_id <> recipient_id)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('personal_shares');
    }
};
