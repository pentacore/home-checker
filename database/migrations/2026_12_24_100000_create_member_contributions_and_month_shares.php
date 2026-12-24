<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Only adds, with a default wherever a column is required, so the released code keeps working.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role')->default('manager');
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampTz('sessions_revoked_at')->nullable();
        });

        DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_known CHECK (role IN ('manager', 'contributor'))");

        // How a member contributes from a month on. A change adds a row, as for incomes.
        Schema::create('member_contributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            // The amount per month of a `fixed` contribution; the other kinds have none.
            $table->bigInteger('amount_minor')->nullable();
            $table->char('currency', 3);
            $table->date('valid_from');
            $table->timestamps();

            $table->unique(['user_id', 'valid_from']);
        });

        DB::statement("ALTER TABLE member_contributions ADD CONSTRAINT member_contributions_kind_known CHECK (kind IN ('share', 'fixed', 'none'))");
        DB::statement('ALTER TABLE member_contributions ADD CONSTRAINT member_contributions_valid_from_first_of_month CHECK (EXTRACT(DAY FROM valid_from) = 1)');
        DB::statement("ALTER TABLE member_contributions ADD CONSTRAINT member_contributions_amount_only_when_fixed CHECK ((amount_minor IS NOT NULL) = (kind = 'fixed'))");
        DB::statement('ALTER TABLE member_contributions ADD CONSTRAINT member_contributions_amount_positive CHECK (amount_minor IS NULL OR amount_minor > 0)');

        // The people of a stored month besides the payer, each with what was said about their transfer.
        Schema::create('cost_month_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cost_month_id')->constrained('cost_months')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind');
            $table->bigInteger('fixed_minor')->nullable();
            // Frozen when the month closes, cleared when it reopens.
            $table->bigInteger('calculated_minor')->nullable();
            // A transfer set by hand instead of the calculated one, always with the reason.
            $table->bigInteger('override_minor')->nullable();
            $table->text('override_reason')->nullable();
            $table->timestampTz('received_at')->nullable();
            $table->timestamps();

            $table->unique(['cost_month_id', 'user_id']);
        });

        DB::statement("ALTER TABLE cost_month_members ADD CONSTRAINT cost_month_members_kind_known CHECK (kind IN ('share', 'fixed'))");
        DB::statement("ALTER TABLE cost_month_members ADD CONSTRAINT cost_month_members_fixed_only_when_fixed CHECK ((fixed_minor IS NOT NULL) = (kind = 'fixed'))");
        DB::statement('ALTER TABLE cost_month_members ADD CONSTRAINT cost_month_members_override_with_reason CHECK ((override_minor IS NULL) = (override_reason IS NULL))');
        DB::statement('ALTER TABLE cost_month_members ADD CONSTRAINT cost_month_members_override_not_negative CHECK (override_minor IS NULL OR override_minor >= 0)');

        // What each sharer's part of a line was when the month closed; removed when it reopens.
        Schema::create('cost_month_line_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cost_month_line_id')->constrained('cost_month_lines')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('ratio', 12, 10);
            $table->bigInteger('part_minor');

            $table->unique(['cost_month_line_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cost_month_line_shares');
        Schema::dropIfExists('cost_month_members');
        Schema::dropIfExists('member_contributions');

        DB::statement('ALTER TABLE users DROP CONSTRAINT users_role_known');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['role', 'deactivated_at', 'sessions_revoked_at']);
        });
    }
};
