<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('idempotency_requests', function (Blueprint $table) {
            $table->char('scope_hash', 64)->primary();
            $table->char('request_hash', 64);
            $table->char('owner_token', 32);
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('active_company_id')->nullable();
            $table->string('branch_scope', 32);
            $table->string('handler', 255)->nullable();
            $table->string('state', 24);
            $table->unsignedBigInteger('started_at');
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->char('response_hash', 64)->nullable();
            $table->unsignedBigInteger('response_expires_at')->nullable();
            $table->index(['state','response_expires_at'], 'idempotency_expired_receipts');
            $table->timestamps();
        });
    }
    public function down(): void
    {
        if (!Schema::hasTable('idempotency_requests')) return;
        if (!config('idempotency.allow_empty_rollback', false)) {
            throw new RuntimeException('Automatic rollback of the durable idempotency ledger is disabled.');
        }
        if (DB::table('idempotency_requests')->exists()) {
            throw new RuntimeException('Idempotency claims must be preserved; automatic rollback is refused while records exist.');
        }
        Schema::dropIfExists('idempotency_requests');
    }
};
