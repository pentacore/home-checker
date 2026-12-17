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
        // user_id and token_id are plain numbers without a foreign key: the trail outlives a user or a token.
        Schema::create('audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('token_id')->nullable();
            $table->string('channel');
            $table->string('tool')->nullable();
            $table->uuid('call_id')->nullable();
            $table->string('event');
            $table->string('auditable_type');
            $table->unsignedBigInteger('auditable_id');
            $table->jsonb('old_values');
            $table->jsonb('new_values');
            $table->timestamp('created_at');

            $table->index(['household_id', 'created_at', 'id']);
            $table->index(['auditable_type', 'auditable_id']);
        });

        // The trail is append-only: a row is never edited or removed, not even by a stray query. A function outlives
        // `migrate:fresh`, which only drops tables, so it is created or replaced.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audits_forbid_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'The audits table is append-only: % is not allowed.', TG_OP;
            END;
            $$
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audits_forbid_change BEFORE UPDATE OR DELETE ON audits
            FOR EACH ROW EXECUTE FUNCTION audits_forbid_change()
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS audits_forbid_change ON audits');
        DB::unprepared('DROP FUNCTION IF EXISTS audits_forbid_change()');

        Schema::dropIfExists('audits');
    }
};
