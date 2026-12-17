<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The API refuses a binding end before the opening month (`after_or_equal`); the database now keeps it too. Existing rows
     * are safe: both requests have always held the rule, and a part is never written any other way.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE mortgage_parts ADD CONSTRAINT mortgage_parts_binding_not_before_opening CHECK (rate_binding_ends_on IS NULL OR rate_binding_ends_on >= opening_month)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE mortgage_parts DROP CONSTRAINT mortgage_parts_binding_not_before_opening');
    }
};
