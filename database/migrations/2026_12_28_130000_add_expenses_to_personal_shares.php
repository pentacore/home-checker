<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. A whole page that is shared already was so before there were expenses: null says that its owner has not
     * been asked about them, which gives as little as a no. Less than the whole page never includes them.
     */
    public function up(): void
    {
        Schema::table('personal_shares', function (Blueprint $table): void {
            $table->boolean('includes_expenses')->nullable();
        });

        DB::table('personal_shares')->where('level', '<>', 'all')->update(['includes_expenses' => false]);
        DB::statement("ALTER TABLE personal_shares ADD CONSTRAINT personal_shares_expenses_with_all CHECK (level = 'all' OR includes_expenses IS FALSE)");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE personal_shares DROP CONSTRAINT personal_shares_expenses_with_all');

        Schema::table('personal_shares', function (Blueprint $table): void {
            $table->dropColumn('includes_expenses');
        });
    }
};
