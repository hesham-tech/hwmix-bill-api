<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('export_import_jobs', function (Blueprint $table) {
            // NULL identifies historical public files, never silently reclassify them.
            $table->string('file_disk', 20)->nullable();
            $table->text('legacy_public_path')->nullable();
            $table->char('input_sha256', 64)->nullable();
            $table->uuid('lease_owner')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('worker_failure_at')->nullable();
        });
        Schema::create('import_row_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_id')->constrained('export_import_jobs')->cascadeOnDelete();
            $table->unsignedBigInteger('row_number');
            $table->char('fingerprint', 64);
            $table->string('status', 16);
            // Product deletion must not erase evidence that this row already ran.
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['job_id', 'row_number']);
            $table->index(['job_id', 'status']);
        });
    }

    public function down(): void
    {
        // A destructive rollback would remove the duplicate-execution guarantee.
        throw new RuntimeException('Retain the import ledger; roll back application code separately.');
    }
};
