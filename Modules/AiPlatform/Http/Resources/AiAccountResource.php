<?php
namespace Modules\AiPlatform\Http\Resources;
use Illuminate\Http\Resources\Json\JsonResource;
final class AiAccountResource extends JsonResource
{
    public function toArray($request): array
    {
        $data=$this->resource->only(['id','company_id','account_scope','ai_provider_id','label','api_key_hint','custom_base_url','priority','is_active','health_status','health_checked_at','last_used_at','expires_at','rotation_reminder_at','quota_tokens_per_day','quota_tokens_per_month','quota_requests_per_min','used_tokens_today','used_tokens_this_month','failed_attempts','created_at','updated_at']);
        $base=$data['custom_base_url'] ?? null;
        $data['custom_base_url_blocked']=$base && !in_array(rtrim($base,'/'),\Modules\AiPlatform\Services\Security\ProviderHttp::BASES,true);
        if($data['custom_base_url_blocked'])$data['custom_base_url']=null;
        if($this->resource->relationLoaded('provider'))$data['provider']=$this->resource->provider ? (new AiProviderResource($this->resource->provider))->resolve($request) : null;
        return $data;
    }
}
