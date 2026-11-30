<?php
namespace App\Http\Middleware;

use App\Policies\ActivityLogPolicy;
use Closure;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{DB, Log};
use Symfony\Component\HttpFoundation\Response;

/** يثبت سياق الشركة والفرع وصلاحية القراءة قبل الوصول إلى بيانات السجل. */
final class EnsureActivityLogAccess
{
    public const CONTEXT = 'activity_log_context';
    public function __construct(private ActivityLogPolicy $policy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) return $this->deny('يجب تسجيل الدخول.', 401);
        $company = (int) $user->active_company_id;
        setPermissionsTeamId($company > 0 ? $company : null);
        $user->unsetRelation('permissions')->unsetRelation('roles');
        $level = $this->policy->level($user);
        if ($level === null) return $this->deny('ليس لديك صلاحية لقراءة سجلات النشاط.', 403);
        $super = $user->checkPermissionTo(perm_key('admin.super'));
        $manager = $super || $user->checkPermissionTo(perm_key('admin.company'));
        $record = $company > 0 ? DB::table('companies')->where('id', $company)->whereNull('deleted_at')->first(['id', 'name']) : null;
        if (!$record) return $this->deny('اختر شركة نشطة صالحة لقراءة سجلاتها.', 422);
        if (!$super && !DB::table('company_user')->where('company_id', $company)->where('user_id', $user->id)->where('status', 'active')->exists()) {
            return $this->deny('لا تملك عضوية فعالة في الشركة.', 403);
        }
        if ($request->exists('company_id') && (!is_scalar($request->input('company_id')) || !ctype_digit((string) $request->input('company_id')) || (int) $request->input('company_id') !== $company)) {
            return $this->deny('لا يمكن تغيير شركة السجل من الطلب.', 403);
        }
        // Intersect assignment with this company's live branches; a foreign header never falls back silently.
        $branches = DB::table('branches')->where('company_id', $company)->whereNull('deleted_at');
        if (!$manager) $branches->whereIn('id', $user->getAllowedBranchIds());
        $allowed = $branches->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $branch = $request->hasHeader('X-Branch-Id') ? $request->header('X-Branch-Id')
            : (config('app.active_branch_id') ?? $user->branch_id ?? ($manager ? 'all' : ($allowed[0] ?? null)));
        if ($branch === 'all') {
            $selected = $manager ? null : $allowed;
        } elseif (is_scalar($branch) && ctype_digit((string) $branch) && in_array((int) $branch, $allowed, true)) {
            $selected = [(int) $branch];
        } else return $this->deny('الفرع المطلوب غير مصرح به.', 403);
        if (!$manager && !$selected) return $this->deny('لا يوجد فرع مصرح به.', 403);
        $request->attributes->set(self::CONTEXT, ['company_id' => $company, 'company_name' => $record->name,
            'actor_id' => (int) $user->id, 'level' => $level, 'branches' => $selected]);
        // Super bypasses permission/membership only; it never silently widens the tenant scope.
        if ($super) Log::notice('activity_log.super_read', ['actor_id' => (int) $user->id, 'company_id' => $company, 'action' => $request->route()?->getActionMethod()]);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    private function deny(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['status' => false, 'message' => $message], $status);
    }
}
