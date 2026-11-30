<?php
namespace App\Http\Resources;

use App\Http\Middleware\EnsureActivityLogAccess;
use App\Support\ActivityLogData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** يعرض بيانات السجل المسموح بها فقط، دون تسلسل موديل المستخدم أو الكيان المرتبط. */
final class ActivityLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $context = $request->attributes->get(EnsureActivityLogAccess::CONTEXT);
        $old = ActivityLogData::payload($this->old_values ?? $this->data_old);
        $new = ActivityLogData::payload($this->new_values ?? $this->data_new);
        return [
            'id' => $this->id, 'company_id' => $this->company_id, 'branch_id' => $this->branch_id,
            'user_id' => $this->user_id, 'created_by' => $this->created_by,
            'action' => $this->action, 'description' => $this->description,
            'model' => $this->model, 'row_id' => $this->row_id,
            'subject_type' => $this->model, 'subject_id' => $this->row_id,
            'old_values' => $old, 'new_values' => $new, 'data_old' => $old, 'data_new' => $new,
            'metadata' => ActivityLogData::payload($this->metadata),
            'ip_address' => $this->ip_address, 'user_agent' => $this->user_agent,
            'url' => ActivityLogData::path($this->url),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'user' => $this->actor_id ? ['id' => $this->actor_id, 'nickname' => $this->actor_nickname,
                'name' => $this->actor_name ?: $this->actor_nickname, 'avatar_url' => null] : null,
            'company' => ['id' => $this->company_id, 'name' => $context['company_name'] ?? null],
        ];
    }
}
