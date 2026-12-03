<?php
namespace Modules\AiPlatform\Http\Requests\Admin;

final class AiAccountRequest extends AiAdminWriteRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes|required';
        return [
            'ai_provider_id' => $required.'|integer|exists:ai_providers,id',
            'label' => $required.'|string|max:150',
            'api_key_encrypted' => $this->isMethod('POST') ? 'required|string|max:16384' : 'nullable|string|max:16384',
            'custom_base_url' => 'nullable|url|max:300', 'priority' => 'nullable|integer|min:0|max:127',
        ];
    }
    public function withValidator($validator): void
    {
        $validator->after(function($validator){
            if($validator->errors()->isNotEmpty())return;
            $record=$this->route('id') ? \Modules\AiPlatform\Models\AiProviderAccount::where('company_id',\Modules\AiPlatform\Services\AiAdminScope::accountOrPrompt($this))->find($this->route('id')) : null;
            if($this->route('id') && !$record)return;
            $base=$this->exists('custom_base_url') ? $this->input('custom_base_url') : $record?->custom_base_url;
            $providerId=$this->input('ai_provider_id',$record?->ai_provider_id);
            $provider=\Modules\AiPlatform\Models\AiProvider::find($providerId);
            if($record && (int)$providerId!==(int)$record->ai_provider_id && !$this->filled('api_key_encrypted'))$validator->errors()->add('api_key_encrypted','أدخل مفتاحًا جديدًا عند تغيير المزود.');
            try{\Modules\AiPlatform\Services\Security\ProviderHttp::providerBase($provider);\Modules\AiPlatform\Services\Security\ProviderHttp::base((string)$provider->key,$base);}
            catch(\InvalidArgumentException $e){$validator->errors()->add('custom_base_url','عنوان المزود غير معتمد؛ استخدم العنوان الرسمي أو اتركه فارغًا.');}
        });
    }
}
