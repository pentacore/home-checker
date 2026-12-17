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
        // An invoice PDF that was uploaded, what the AI read from it, and (once a person has confirmed it) the month line it
        // went to. The PDF itself is on the private disk at `path`, which no response ever shows.
        Schema::create('invoice_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->string('status');
            // What the person called the file, cleaned; never used to build a path.
            $table->string('original_name');
            $table->string('path');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->jsonb('extracted')->nullable();
            $table->text('error')->nullable();
            // Plain numbers: the import outlives the user.
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('cost_month_line_id')->nullable()->constrained('cost_month_lines')->nullOnDelete();
            $table->timestamps();

            $table->index(['household_id', 'status', 'id']);
            $table->index(['household_id', 'sha256']);
        });

        DB::statement("ALTER TABLE invoice_imports ADD CONSTRAINT invoice_imports_status_known CHECK (status IN ('queued', 'extracted', 'failed', 'confirmed', 'discarded'))");
        DB::statement("ALTER TABLE invoice_imports ADD CONSTRAINT invoice_imports_sha256_hex CHECK (sha256 ~ '^[0-9a-f]{64}$')");
        DB::statement('ALTER TABLE invoice_imports ADD CONSTRAINT invoice_imports_size_positive CHECK (size_bytes > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoice_imports');
    }
};
