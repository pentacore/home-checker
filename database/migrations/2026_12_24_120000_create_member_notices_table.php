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
        // What others changed in a person's account, for them to see at their next sign-in.
        Schema::create('member_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind');
            $table->timestampTz('created_at');
            $table->timestampTz('seen_at')->nullable();

            $table->index(['user_id', 'seen_at']);
        });

        // To the microsecond: a sign-in in the same second as the revocation is before it or after it.
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('sessions_revoked_at', 6)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('sessions_revoked_at')->nullable()->change();
        });

        Schema::dropIfExists('member_notices');
    }
};
