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
        // One entry of the ledger: who paid, how much, and (in `ledger_shares`) who it was for. An IOU is an entry with one
        // share and a payment is an IOU the other way round; `kind` is for display and filtering only.
        Schema::create('ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->date('occurred_on');
            $table->string('description');
            // A member (a user) or a contact. The id points into one of two tables, so it has no foreign key: the
            // recorder checks that the party belongs to the household.
            $table->string('payer_type');
            $table->unsignedBigInteger('payer_id');
            // The total in the currency it was paid in, and in the household's base currency at `rate`.
            $table->char('currency', 3);
            $table->bigInteger('total_minor');
            // Units of the base currency per unit of `currency`; null when the entry is in the base currency.
            $table->decimal('rate', 18, 8)->nullable();
            $table->date('rate_date')->nullable();
            $table->boolean('rate_overridden')->default(false);
            $table->bigInteger('base_total_minor');
            // Who recorded it. A plain number: the entry outlives the user.
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['household_id', 'occurred_on', 'id']);
            $table->index(['payer_type', 'payer_id']);
        });

        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_kind_known CHECK (kind IN ('expense', 'debt', 'payment'))");
        DB::statement("ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_payer_type_known CHECK (payer_type IN ('member', 'contact'))");
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_total_positive CHECK (total_minor > 0)');
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_base_total_not_negative CHECK (base_total_minor >= 0)');
        // A rate typed by hand is a rate: the flag never stands alone.
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_override_with_rate CHECK (NOT rate_overridden OR rate IS NOT NULL)');

        Schema::create('ledger_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ledger_entry_id')->constrained('ledger_entries')->cascadeOnDelete();
            $table->string('party_type');
            $table->unsignedBigInteger('party_id');
            // What the party's share is in the entry's currency and in the base currency; both add up to the entry's
            // totals, which the recorder makes sure of with the largest remainder method.
            $table->bigInteger('amount_minor');
            $table->bigInteger('base_amount_minor');
            $table->timestamps();

            $table->unique(['ledger_entry_id', 'party_type', 'party_id']);
            $table->index(['party_type', 'party_id']);
        });

        DB::statement("ALTER TABLE ledger_shares ADD CONSTRAINT ledger_shares_party_type_known CHECK (party_type IN ('member', 'contact'))");
        DB::statement('ALTER TABLE ledger_shares ADD CONSTRAINT ledger_shares_amount_not_negative CHECK (amount_minor >= 0)');
        DB::statement('ALTER TABLE ledger_shares ADD CONSTRAINT ledger_shares_base_amount_not_negative CHECK (base_amount_minor >= 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_shares');
        Schema::dropIfExists('ledger_entries');
    }
};
