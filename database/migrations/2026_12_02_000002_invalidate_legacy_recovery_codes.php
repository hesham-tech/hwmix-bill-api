<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void
    {
        // Old six-character codes must not remain in plaintext; users request a fresh code.
        DB::table('password_reset_tokens')->whereRaw('length(token) = 6')->delete();
    }
    public function down(): void
    {
        // Revoked credentials are never restored.
    }
};
