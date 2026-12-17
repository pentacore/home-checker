<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The recorder refuses an entry above 99 999 999 999 minor units, in its own and in the base currency. The database
     * says so too, so that no write that bypasses it can make the sum of the shares overflow a bigint.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_amounts_capped CHECK (total_minor <= 99999999999 AND base_total_minor <= 99999999999)');
        DB::statement('ALTER TABLE ledger_shares ADD CONSTRAINT ledger_shares_amounts_capped CHECK (amount_minor <= 99999999999 AND base_amount_minor <= 99999999999)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE ledger_shares DROP CONSTRAINT ledger_shares_amounts_capped');
        DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT ledger_entries_amounts_capped');
    }
};
