<?php

namespace Modules\ExportImport\Http\Controllers;

//   متحكم لإدارة وجدولة وتنزيل ملفات التصدير والاستيراد بالخلفية لكل شركة.

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\ExportImport\Models\ExportImportJob;
use Modules\ExportImport\Http\Resources\ExportImportJobResource;
use Modules\ExportImport\Jobs\PrivateExportJob;
use Modules\ExportImport\Jobs\PrivateImportJob;
use Modules\ExportImport\Services\ExportBranchContext;
use Modules\ExportImport\Services\{JobFiles, ImportSummary};

class ExportImportController extends Controller
{
    /**
     * عرض قائمة بمهام التصدير والاستيراد السابقة والجارية للشركة.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();
            $company = (int) $user->active_company_id;
            abort_unless($company > 0, 404);
            setPermissionsTeamId($company);
            $user->unsetRelation('permissions')->unsetRelation('roles');
            $super = $user->checkPermissionTo(perm_key('admin.super'));
            abort_unless($super || DB::table('company_user')->where('user_id', $user->id)
                ->where('company_id', $company)->where('status', 'active')->exists(), 404);
            // التحقق من الصلاحية الافتراضية
            $canExport = $super || $user->checkPermissionTo(perm_key('products.export'));
            $canImport = $super || $user->checkPermissionTo(perm_key('products.import'));
            if (!$canExport && !$canImport) {
                return api_forbidden('غير مصرح لك باستعراض سجلات التصدير والاستيراد.');
            }

            $jobs = ExportImportJob::withoutGlobalScope('company_filter')->where('company_id', $company)
                ->where('model_type', 'products')->whereNotNull('branch_id')
                ->whereIn('type', array_keys(array_filter(['export' => $canExport, 'import' => $canImport])))
                ->orderBy('id', 'desc')->paginate(15);
            return api_success(ExportImportJobResource::collection($jobs), 'تم جلب سجلات التصدير والاستيراد بنجاح');
        } catch (\Throwable $e) {
            return api_exception($e);
        }
    }

    /**
     * جلب تفاصيل وحالة مهمة تصدير/استيراد محددة.
     */
    public function show($id): JsonResponse
    {
        try {
            $job = $this->authorizedJob($id);
            return api_success(new ExportImportJobResource($job), 'تم جلب تفاصيل المهمة بنجاح');
        } catch (\Throwable $e) {
            return api_exception($e);
        }
    }

    /**
     * جدولة عملية تصدير جديدة بالخلفية.
     */
    public function export(Request $request): JsonResponse
    {
        $request->validate([
            'model_type' => 'required|string|in:products'
        ]);

        try {
            $modelType = $request->model_type;

            $context = ExportBranchContext::resolve(Auth::user(), $request);

            // التحقق من الصلاحيات حسب نوع الكيان
            if ($modelType === 'products' && !Auth::user()->hasPermissionTo(perm_key('products.export')) && !Auth::user()->hasPermissionTo(perm_key('admin.super'))) {
                return api_forbidden('غير مصرح لك بتصدير المنتجات.');
            }

            // إنشاء سجل المهمة بالـ DB
            $job = ExportImportJob::create([
                'type' => 'export',
                'model_type' => $modelType,
                'status' => 'pending',
                'progress' => 0,
                'company_id' => $context['company_id'],
                'branch_id' => $context['branch_id'],
                'created_by' => Auth::id(),
                'file_disk' => 'local',
            ]);

            // إطلاق المهمة بالخلفية
            PrivateExportJob::dispatch($job->id);

            return api_success(new ExportImportJobResource($job), 'تم جدولة عملية التصدير بالخلفية بنجاح.', 202);
        } catch (\Throwable $e) {
            return api_exception($e);
        }
    }

    /**
     * جدولة عملية استيراد جديدة بالخلفية.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'model_type' => 'required|string|in:products',
            'file' => 'required|file|mimes:csv,txt|max:10240' // الحد الأقصى 10 ميجا
        ]);

        $path = null;
        $job = null;
        try {
            $modelType = $request->model_type;
            $context = ExportBranchContext::resolve(Auth::user(), $request);

            // التحقق من الصلاحيات
            if ($modelType === 'products' && !Auth::user()->hasPermissionTo(perm_key('products.import')) && !Auth::user()->hasPermissionTo(perm_key('admin.super'))) {
                return api_forbidden('غير مصرح لك باستيراد المنتجات.');
            }

            // رفع وحفظ الملف مؤقتاً في القرص
            $path = $request->file('file')->store('imports/' . $context['company_id'], 'local');
            if (!$path) throw new \RuntimeException('Import storage failed');
            $fingerprint = JobFiles::hash('local', $path);

            // إنشاء سجل المهمة بالـ DB
            $job = ExportImportJob::create([
                'type' => 'import',
                'model_type' => $modelType,
                'status' => 'pending',
                'progress' => 0,
                'file_path' => $path,
                'file_disk' => 'local',
                'input_sha256' => $fingerprint,
                'company_id' => $context['company_id'],
                'branch_id' => $context['branch_id'],
                'created_by' => Auth::id(),
            ]);

            // إطلاق المهمة بالخلفية
            PrivateImportJob::dispatch($job->id);

            return api_success(new ExportImportJobResource($job), 'تم رفع الملف وجدولة عملية الاستيراد بالخلفية بنجاح.', 202);
        } catch (\Throwable $e) {
            // If the DB record exists, a queue may already have accepted the job.
            // Keep its private source for safe retry; only remove unreferenced uploads.
            if ($path && !$job) { try { Storage::disk('local')->delete($path); } catch (\Throwable) {} }
            return api_exception($e);
        }
    }

    /**
     * تحميل الملف الناتج عن التصدير بشكل آمن.
     */
    public function download($id)
    {
        $user = Auth::user();
        abort_unless($user, 401);

        // Use the authenticated account's company, never an arbitrary request header.
        $companyId = (int) $user->active_company_id;
        abort_unless($companyId > 0, 404);
        // Resolve permissions in the same company used by the download query.
        setPermissionsTeamId($companyId);
        $user->unsetRelation('permissions');
        $user->unsetRelation('roles');
        $isSuper = $user->checkPermissionTo(perm_key('admin.super'));
        abort_unless($isSuper || DB::table('company_user')
            ->where('user_id', $user->id)->where('company_id', $companyId)
            ->where('status', 'active')->exists(), 404);

        // Replace only the header-driven company scope; keep branch and soft-delete scopes.
        $job = ExportImportJob::withoutGlobalScope('company_filter')
            ->where('company_id', $companyId)->where('type', 'export')->find($id);
        // The application's custom exception handler does not normalize ModelNotFoundException.
        abort_unless($job, 404);
        // Older company-wide files cannot safely be relabelled as a single branch export.
        abort_unless($job->branch_id && DB::table('branches')->where('id', $job->branch_id)
            ->where('company_id', $companyId)->whereNull('deleted_at')->exists(), 404);

        // Products are the only implemented exporter with a defined export permission.
        abort_unless($job->model_type === 'products'
            && ($isSuper || $user->checkPermissionTo(perm_key('products.export'))), 403);

        abort_unless($job->status === 'completed' && $job->file_path, 404);
        try { $disk = Storage::disk(JobFiles::disk($job)); } catch (\RuntimeException) { abort(404); }
        abort_unless($disk->exists($job->file_path), 404);

        // Expected 401/403/404 errors must not become a 500 containing exception details.
        return $disk->download($job->file_path, 'products_export_'.$job->id.'.csv', [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Status and row details use the same trusted company and branch boundaries as downloads. */
    private function authorizedJob($id): ExportImportJob
    {
        $user = Auth::user();
        abort_unless($user, 401);
        $company = (int) $user->active_company_id;
        abort_unless($company > 0, 404);
        setPermissionsTeamId($company);
        $user->unsetRelation('permissions')->unsetRelation('roles');
        $super = $user->checkPermissionTo(perm_key('admin.super'));
        abort_unless($super || DB::table('company_user')->where('user_id', $user->id)
            ->where('company_id', $company)->where('status', 'active')->exists(), 404);
        $job = ExportImportJob::withoutGlobalScope('company_filter')->where('company_id', $company)->find($id);
        abort_unless($job && $job->branch_id && DB::table('branches')->where('id', $job->branch_id)
            ->where('company_id', $company)->whereNull('deleted_at')->exists(), 404);
        $permission = $job->type === 'import' ? 'products.import' : 'products.export';
        abort_unless($job->model_type === 'products' && ($super || $user->checkPermissionTo(perm_key($permission))), 403);
        return $job;
    }

    public function errors($id)
    {
        $job = $this->authorizedJob($id);
        abort_unless($job->type === 'import' && $job->input_sha256, 404);
        abort_unless($job->updated_at && $job->updated_at->gte(now()->subDays(30)), 404);
        return response()->streamDownload(function () use ($job) {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['record', 'reason'], ',', '"', '');
            DB::table('import_row_results')->where('job_id', $job->id)->where('status', 'failed')
                ->orderBy('id')->chunkById(100, function ($rows) use ($stream) {
                    foreach ($rows as $row) fputcsv($stream, [$row->row_number,
                        ImportSummary::REASONS[$row->error_code] ?? 'تعذرت معالجة السجل.'], ',', '"', '');
                });
            fclose($stream);
        }, 'import_errors_'.$job->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
