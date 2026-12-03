<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        if(!Schema::hasColumn('ai_prompts','description'))Schema::table('ai_prompts',fn(Blueprint $table)=>$table->text('description')->nullable());
        if(!Schema::hasColumn('ai_agents','system_prompt'))Schema::table('ai_agents',fn(Blueprint $table)=>$table->longText('system_prompt')->nullable());
    }
    public function down(): void
    {
        throw new \RuntimeException('Preserve AI content fields; roll back application only after compatibility review.');
    }
};
