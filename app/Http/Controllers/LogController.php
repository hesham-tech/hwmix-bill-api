<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\LogResource;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class LogController extends Controller
{
    /**
     * @group 07. الإدارة وسجلات النظام
     * 
     * عرض سجلات التدقيق
     * 
     * استرجاع سجلات العمليات المالية والإدارية الحساسة لغرض التدقيق والمراجعة.
     * 
     * @queryParam created_at_from date التاريخ من.
     * @queryParam created_at_to date التاريخ إلى.
     * 
     * @apiResourceCollection App\Http\Resources\LogResource
     * @apiResourceModel App\Models\ActivityLog
     */
    public function index(Request $request): JsonResponse
    {
        return app(ActivityController::class)->index($request);
    }

    /**
     * @group 07. الإدارة وسجلات النظام
     * 
     * التراجع عن عملية (Undo)
     * 
     * إمكانية التراجع عن عملية حذف أو تعديل أو إضافة تمت من خلال سجل النشاط لاستعادة الحالة السابقة للبيانات.
     * 
     * @urlParam logId required معرف سجل النشاط المراد التراجع عنه. Example: 1
     */
    public function undo(Request $request, int $logId): JsonResponse
    {
        try {
            /** @var \App\Models\User $authUser */
            $authUser = Auth::user();
            $companyId = $authUser->active_company_id ?? null;

            // التحقق الأساسي: إذا لم يكن المستخدم مرتبطًا بشركة
            if (!$authUser) {
                return api_unauthorized('يتطلب المصادقة.');
            }
            if (!$companyId) {
                return api_forbidden('يتطلب الارتباط بالشركة.');
            }

            $log = ActivityLog::where('id', $logId)->first();

            // إذا لم يتم العثور على السجل
            if (!$log) {
                return api_not_found('سجل النشاط غير موجود.');
            }

            // إذا لم يكن السجل تابعًا للشركة النشطة للمستخدم (إلا إذا كان سوبر أدمن)
            if ($log->company_id !== $companyId && !$authUser->hasPermissionTo(perm_key('admin.super'))) {
                return api_forbidden('سجل النشاط غير مصرح بالوصول إليه لشركتك.');
            }

            // التحقق من صلاحيات التراجع/الحذف
            $canUndo = false;
            if ($authUser->hasPermissionTo(perm_key('admin.super'))) {
                $canUndo = true; // المسؤول العام يمكنه التراجع عن أي شيء
            } elseif ($authUser->hasPermissionTo(perm_key('activity_logs.delete_all'))) {
                // يمكنه التراجع عن أي سجل ضمن الشركة النشطة
                $canUndo = true; // تم التحقق من company_id أعلاه
            } elseif ($authUser->hasPermissionTo(perm_key('activity_logs.delete_children'))) {
                // يمكنه التراجع عن سجلات أنشأها هو أو أحد التابعين له، ضمن الشركة النشطة
                $descendantUserIds = $authUser->getDescendantUserIds();
                $descendantUserIds[] = $authUser->id; // إضافة معرف المستخدم نفسه
                $canUndo = in_array($log->created_by_user_id, $descendantUserIds);
            } elseif ($authUser->hasPermissionTo(perm_key('activity_logs.delete_self'))) {
                // يمكنه التراجع عن سجلات أنشأها هو فقط، ضمن الشركة النشطة
                $canUndo = ($log->created_by_user_id === $authUser->id);
            }

            if (!$canUndo) {
                return api_forbidden('ليس لديك صلاحية للتراجع عن سجل النشاط هذا.');
            }

            // بدء عملية قاعدة البيانات لضمان الاتساق
            DB::beginTransaction();
            try {
                $modelClass = $log->model_type;

                // التأكد من أن موديل الفئة موجود وقابل للإنشاء/التحديث/الحذف
                if (!class_exists($modelClass)) {
                    DB::rollBack();
                    return api_error('فئة النموذج الهدف غير موجودة.', [], 500);
                }

                $affectedModel = null;

                // استعادة البيانات القديمة بناءً على نوع النشاط
                if ($log->action === 'deleted') {
                    $model = new $modelClass();
                    $restoredModel = $model->create($log->data_old);
                    $affectedModel = $restoredModel;
                } elseif ($log->action === 'updated') {
                    $existingModel = $modelClass::find($log->model_id);
                    if ($existingModel) {
                        $existingModel->update($log->data_old);
                        $affectedModel = $existingModel;
                    } else {
                        DB::rollBack();
                        return api_not_found('السجل الأصلي غير موجود للتراجع عن التحديث.');
                    }
                } elseif ($log->action === 'created') {
                    $existingModel = $modelClass::find($log->model_id);
                    if ($existingModel) {
                        // نسخ الكائن قبل حذفه لإرجاعه في الاستجابة
                        $deletedModel = $existingModel->replicate();
                        // قد تحتاج إلى نسخ العلاقات إذا كانت ضرورية في المورد
                        // $deletedModel->setRelations($existingModel->getRelations());
                        $existingModel->delete();
                        $affectedModel = $deletedModel;
                    } else {
                        DB::rollBack();
                        return api_not_found('السجل الأصلي غير موجود للتراجع عن الإنشاء.');
                    }
                } else {
                    DB::rollBack();
                    return api_error('إجراء سجل النشاط غير مدعوم للتراجع.', [], 400);
                }

                DB::commit();
                // إذا كان النموذج المتأثر هو مورد، قم بتغليفه بمورد مناسب
                if ($affectedModel instanceof \Illuminate\Database\Eloquent\Model) {
                    return api_success(new LogResource($log), 'تم التراجع عن العملية بنجاح.');
                }

                return api_success([], 'تم التراجع عن العملية بنجاح.'); // في حال عدم وجود نموذج متأثر مباشر للعودة
            } catch (Throwable $e) {
                DB::rollBack();
                return api_exception($e);
            }
        } catch (Throwable $e) {
            return api_exception($e);
        }
    }
}
