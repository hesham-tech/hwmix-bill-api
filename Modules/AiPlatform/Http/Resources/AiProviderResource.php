<?php
namespace Modules\AiPlatform\Http\Resources;
use Illuminate\Http\Resources\Json\JsonResource;
final class AiProviderResource extends JsonResource
{
    public function toArray($request): array
    {
        $data=$this->resource->only(['id','key','label','type','base_url','docs_url','logo_url','is_active','sort_order']);
        try{\Modules\AiPlatform\Services\Security\ProviderHttp::providerBase($this->resource);$data['supports_secure_transport']=true;}catch(\InvalidArgumentException $e){$data['supports_secure_transport']=false;$data['base_url']=null;}
        if($this->resource->relationLoaded('accounts'))$data['accounts']=AiAccountResource::collection($this->resource->accounts)->resolve($request);
        return $data;
    }
}
