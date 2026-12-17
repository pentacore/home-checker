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
        // A stored month: opened from the rules, then closed and frozen. `planned` is only ever computed, so only
        // `open` and `closed` are stored.
        Schema::create('cost_months', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            // The first day of the month. The unique index is what lets a month open at most once, whoever races.
            $table->date('month');
            $table->string('status');
            // The two people the month is split between, as they were when it opened.
            $table->foreignId('payer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('partner_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('opened_at');
            $table->timestampTz('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            // Frozen when the month closes, cleared when it reopens.
            $table->bigInteger('shared_total_minor')->nullable();
            $table->bigInteger('calculated_transfer_minor')->nullable();
            // A transfer set by hand instead of the calculated one, always with the reason.
            $table->bigInteger('transfer_override_minor')->nullable();
            $table->text('transfer_override_reason')->nullable();
            $table->timestampTz('transfer_received_at')->nullable();
            $table->timestamps();

            $table->unique(['household_id', 'month']);
        });

        DB::statement('ALTER TABLE cost_months ADD CONSTRAINT cost_months_month_first_of_month CHECK (EXTRACT(DAY FROM month) = 1)');
        DB::statement("ALTER TABLE cost_months ADD CONSTRAINT cost_months_status_known CHECK (status IN ('open', 'closed'))");
        // An override and its reason go together: a hardcoded transfer is visible data, never a bare number.
        DB::statement('ALTER TABLE cost_months ADD CONSTRAINT cost_months_override_with_reason CHECK ((transfer_override_minor IS NULL) = (transfer_override_reason IS NULL))');
        DB::statement('ALTER TABLE cost_months ADD CONSTRAINT cost_months_override_not_negative CHECK (transfer_override_minor IS NULL OR transfer_override_minor >= 0)');

        // A line of a month. The names and the split rule are snapshots, so renaming an item or changing its rule never
        // rewrites a month that has been lived.
        Schema::create('cost_month_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cost_month_id')->constrained('cost_months')->cascadeOnDelete();
            // Null for a one-off line. An item with a line cannot be deleted.
            $table->foreignId('cost_item_id')->nullable()->constrained('cost_items')->restrictOnDelete();
            $table->string('source');
            $table->string('item_name');
            $table->string('group_name');
            $table->string('split_rule');
            // The currency of the amounts below, the item's.
            $table->char('currency', 3);
            $table->bigInteger('planned_minor');
            $table->bigInteger('actual_minor')->nullable();
            $table->date('occurred_on');
            // Units of the base currency per unit of `currency`, at the rate of `rate_date`; null in the base currency.
            $table->decimal('rate', 18, 8)->nullable();
            $table->date('rate_date')->nullable();
            $table->boolean('rate_overridden')->default(false);
            // The counted amount in the base currency. Null means its conversion is still pending.
            $table->bigInteger('base_minor')->nullable();
            $table->bigInteger('from_savings_minor')->default(0);
            $table->text('note')->nullable();
            // Frozen when the month closes, cleared when it reopens.
            $table->decimal('partner_ratio', 12, 10)->nullable();
            $table->bigInteger('partner_part_minor')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index('cost_item_id');
        });

        // An item makes at most one line in a month; one-off lines have no item and there can be any number of them.
        DB::statement('CREATE UNIQUE INDEX cost_month_lines_month_item_unique ON cost_month_lines (cost_month_id, cost_item_id) WHERE cost_item_id IS NOT NULL');
        DB::statement('ALTER TABLE cost_month_lines ADD CONSTRAINT cost_month_lines_planned_not_negative CHECK (planned_minor >= 0)');
        DB::statement('ALTER TABLE cost_month_lines ADD CONSTRAINT cost_month_lines_actual_not_negative CHECK (actual_minor IS NULL OR actual_minor >= 0)');
        DB::statement('ALTER TABLE cost_month_lines ADD CONSTRAINT cost_month_lines_savings_not_negative CHECK (from_savings_minor >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cost_month_lines');
        Schema::dropIfExists('cost_months');
    }
};
