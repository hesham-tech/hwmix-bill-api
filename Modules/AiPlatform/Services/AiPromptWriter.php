<?php
namespace Modules\AiPlatform\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\{JsonResponse, Exceptions\HttpResponseException};
use Modules\AiPlatform\Models\AiPrompt;
final class AiPromptWriter
{
    public function save(?int $companyId, array $data, $id=null): AiPrompt
    {
        AiAdminSchema::prompts();
        return DB::transaction(function()use($companyId,$data,$id){
            $prompt=$id===null ? new AiPrompt(['company_id'=>$companyId,'type'=>'text','current_version'=>1,'is_active'=>true])
                : AiAdminScope::record(AiPrompt::where('company_id',$companyId)->lockForUpdate(),$id);
            foreach(['key','description','capability_key'] as $field)if(array_key_exists($field,$data))$prompt->$field=$data[$field];
            if(array_key_exists('title',$data))$prompt->label=$data['title'];
            $prompt->save();
            if(array_key_exists('template',$data)){
                $latest=(int)DB::table('ai_prompt_versions')->where('ai_prompt_id',$prompt->id)->max('version');
                if($latest>=127)throw new HttpResponseException(new JsonResponse(['success'=>false,'message'=>'بلغ القالب الحد الأقصى للإصدارات.'],422));
                DB::table('ai_prompt_versions')->where('ai_prompt_id',$prompt->id)->where('locale','ar')->update(['is_active'=>false]);
                DB::table('ai_prompt_versions')->insert(['ai_prompt_id'=>$prompt->id,'company_id'=>$companyId,
                    'version'=>$latest+1,'locale'=>'ar','template'=>$data['template'],'is_active'=>true,'created_at'=>now()]);
                $prompt->current_version=$latest+1;$prompt->save();
            }
            return $prompt->load('currentArabicVersion');
        },3);
    }
}
