<?php

// متحكم استلام واستعراض تقارير الأخطاء من الواجهات وتطبيق النظام.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ErrorReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class ErrorReportController extends Controller
{
    /**
     * Display a listing of error reports (Super Admin only).
     */
    public function index()
    {
        if (!Auth::user()->hasPermissionTo('admin.super')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $reports = ErrorReport::with(['user', 'company'])
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        return response()->json($reports);
    }

    /**
     * Store a new error report.
     */
    public function store(\App\Http\Requests\StoreErrorReportRequest $request)
    {
        $validated=$request->validated();$reference=\App\Support\SafeDiagnostics::id($request);$marker=null;
        $screenshots=app(\App\Services\ErrorReportScreenshot::class);
        try{
            $user=Auth::guard('sanctum')->user();
            if($request->hasFile('screenshot'))$marker=$screenshots->store($request->file('screenshot'));
            $id=\Illuminate\Support\Facades\DB::table('error_reports')->insertGetId([
                'user_id'=>$user?->id,'company_id'=>$user?->active_company_id,'branch_id'=>null,
                'type'=>$validated['type']??'error','message'=>\App\Support\SensitiveData::text($validated['message'],8000),
                'stack_trace'=>isset($validated['stack_trace'])?\App\Support\SensitiveData::text($validated['stack_trace'],40000):null,
                'url'=>\App\Support\SensitiveData::url($validated['url']??null),'browser'=>isset($validated['browser'])?\App\Support\SensitiveData::text($validated['browser'],240):null,
                'os'=>isset($validated['os'])?\App\Support\SensitiveData::text($validated['os'],240):null,
                'user_notes'=>isset($validated['user_notes'])?\App\Support\SensitiveData::text($validated['user_notes'],8000):null,
                'payload'=>isset($validated['payload'])?json_encode($validated['payload'],JSON_THROW_ON_ERROR):null,
                'severity'=>$validated['severity']??'medium','screenshot_url'=>$marker,'status'=>'pending','created_at'=>now(),'updated_at'=>now(),
            ]);
            if(!$id)throw new \RuntimeException('Report was not persisted.');
        }catch(\Throwable $e){
            try{$screenshots->remove($marker);}catch(\Throwable $cleanup){\App\Support\SafeDiagnostics::write('error_report_cleanup_failed',503,$cleanup);}
            $status=$e instanceof \InvalidArgumentException?422:503;
            \App\Support\SafeDiagnostics::write('error_report_store_failed',$status,$e);
            return response()->json(['message'=>$status===422?'الصورة غير صالحة أو أكبر من الحد المسموح.':'تعذر حفظ التقرير الآن؛ حاول لاحقًا.','request_id'=>$reference],$status);
        }
        \App\Support\SafeDiagnostics::write('error_report_saved',201);
        return response()->json(['message'=>'تم استلام تقرير الخطأ بنجاح، شكرًا لمساعدتنا في تحسين النظام.','report_id'=>$id,'request_id'=>$reference],201);
    }

    public function screenshot(Request $request,$id)
    {
        if(!$request->user()?->checkPermissionTo(perm_key('admin.super')))abort(403);
        $report=ErrorReport::findOrFail($id);
        $path=\App\Services\ErrorReportScreenshot::path($report->getRawOriginal('screenshot_url'));
        if(!$path||!\Illuminate\Support\Facades\Storage::disk('local')->exists($path))abort(404);
        return \Illuminate\Support\Facades\Storage::disk('local')->response($path,'error-report-'.$report->id.'.jpg',[
            'Content-Type'=>'image/jpeg','X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store',
        ]);
    }

    /**
     * Update report status (Super Admin only).
     */
    public function update(Request $request, ErrorReport $errorReport)
    {
        if (!Auth::user()->hasPermissionTo('admin.super')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validated = $request->validate([
            'status' => 'required|string|in:pending,in_review,investigating,resolved,closed,ignored',
            'severity' => 'nullable|string|in:low,medium,high,critical',
        ]);

        $errorReport->update($validated);

        return response()->json(['message' => 'تم تحديث حالة التقرير بنجاح.']);
    }
}
