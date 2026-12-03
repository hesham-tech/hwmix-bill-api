<?php
namespace Modules\AiPlatform\Services;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Schema;
final class AiAdminSchema
{
    public static function prompts(): void { self::requireColumn('ai_prompts','description'); }
    public static function agents(): void { self::requireColumn('ai_agents','system_prompt'); }
    private static function requireColumn(string $table,string $column): void
    {
        if(!Schema::hasColumn($table,$column))throw new HttpResponseException(new JsonResponse([
            'success'=>false,'code'=>'ai_admin_schema_unavailable',
            'message'=>'خدمة الحفظ غير جاهزة الآن؛ يلزم استكمال تحديث قاعدة البيانات.',
        ],503));
    }
}
