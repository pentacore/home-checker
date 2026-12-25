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
     * Marks a utility that is paid the month after it is used, such as electricity. Off for every cost there is, so nothing
     * is shown differently until someone turns it on. The previous version of the app neither reads nor writes the column,
     * and the default fills it in, so both can run on the database while the app is replaced.
     */
    public function up(): void
    {
        Schema::table('cost_items', function (Blueprint $table): void {
            $table->boolean('paid_month_after')->default(false);
        });

        // The rule the API validates, kept by the database too: only a utility has a month of use.
        DB::statement('ALTER TABLE cost_items ADD CONSTRAINT cost_items_paid_month_after_is_utility CHECK (NOT paid_month_after OR utility_kind IS NOT NULL)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Postgres drops the check with the column.
        Schema::table('cost_items', function (Blueprint $table): void {
            $table->dropColumn('paid_month_after');
        });
    }
};
