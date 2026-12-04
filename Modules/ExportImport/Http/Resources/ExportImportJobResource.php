<?php

namespace Modules\ExportImport\Http\Resources;

//   مورد بيانات لتغليف وعرض تفاصيل مهام التصدير والاستيراد بشكل JSON موحد وآمن.

use Illuminate\Http\Resources\Json\JsonResource;
use Modules\ExportImport\Services\ImportSummary;

class ExportImportJobResource extends JsonResource
{
    public function toArray($request)
    {
        $expiredFailure = $this->status === 'processing' && $this->worker_failure_at && $this->lease_expires_at
            && \Illuminate\Support\Carbon::parse($this->lease_expires_at)->lte(now());
        $errors = ImportSummary::safe($this->errors);
        if ($expiredFailure) $errors = array_replace($errors ?? [], ['error_code' => 'worker_failed']);
        return [
            'id' => $this->id,
            'type' => $this->type,
            'model_type' => $this->model_type,
            'status' => $expiredFailure ? 'failed' : $this->status,
            'progress' => $this->progress,
            // توفير رابط التحميل الآمن فقط إذا كانت المهمة مكتملة ومسار الملف موجود
            'download_url' => ($this->type === 'export' && $this->model_type === 'products' && $this->status === 'completed' && $this->file_path && $this->branch_id)
                ? route('api.export-import.download', ['id' => $this->id])
                : null,
            'errors' => $errors,
            'company_id' => $this->company_id,
            'branch_id' => $this->branch_id,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
