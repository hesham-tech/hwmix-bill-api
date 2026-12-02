<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\{Auth, DB, Validator};
use Symfony\Component\HttpFoundation\Response;

/** One authorized company per report request, including raw queries and exports. */
final class EnsureReportAccess
{
    public const CONTEXT = 'authorized_report_company';
    private const PERMISSIONS = [
        'SalesReportController' => 'reports.sales',
        'CustomerSupplierReportController' => 'reports.sales',
        'ItemProfitabilityController' => 'reports.profit',
        'ProfitLossReportController' => 'reports.profit',
        'StockReportController' => 'reports.stock',
        'CashFlowReportController' => 'reports.cash_flow',
        'TaxReportController' => 'reports.tax',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) return $this->deny(401);
        $guard = Auth::guard();
        $resolver = $request->getUserResolver();
        $team = getPermissionsTeamId();
        $branch = config('app.active_branch_id');
        $query = $request->query->all(); $body = $request->request->all();
        $header = $request->header('X-HWNIX-COMPANY');
        try {
            // The identity copy is request-local only; no save/update or persistent company switch.
            $identity = clone $user;
            $identity->unsetRelation('permissions')->unsetRelation('roles');
            setPermissionsTeamId($identity->active_company_id ?: null);
            $root = $identity->checkPermissionTo(perm_key('admin.super'));
            $manager = $root || $identity->checkPermissionTo(perm_key('admin.company'));
            $controller = class_basename(explode('@', $request->route()->getActionName())[0]);
            $permission = self::PERMISSIONS[$controller] ?? null;
            if (!$permission || (!$manager && !$identity->checkPermissionTo(perm_key('reports.view_all'))
                && !$identity->checkPermissionTo(perm_key($permission)))) return $this->deny(403);
            if ($request->filled('export') && !$manager && !$identity->checkPermissionTo(perm_key('reports.export'))) return $this->deny(403);

            $validator = Validator::make($request->all(), [
                'company_id'=>'nullable|integer|min:1', 'user_id'=>'nullable|integer|min:1',
                'product_id'=>'nullable|integer|min:1', 'export'=>'nullable|in:pdf,excel,csv',
            ]);
            if ($validator->fails()) return $this->invalid($validator->errors()->toArray());
            $company = (int) ($request->input('company_id') ?: $identity->active_company_id);
            if (!$root && $company !== (int) $identity->active_company_id) return $this->deny(403);
            if (!$company) return $this->deny(422);
            // Header-based resolvers must agree with the single selected company.
            if ($header !== null && (!ctype_digit((string) $header) || (int) $header !== $company)) return $this->deny(403);
            if (!DB::table('companies')->where('id', $company)->whereNull('deleted_at')->exists()) return $this->deny(422);
            if (!$root && !DB::table('company_user')->where('company_id', $company)->where('user_id', $identity->id)->where('status', 'active')->exists()) return $this->deny(403);
            foreach (['user_id','product_id'] as $field) {
                if (!$request->filled($field)) continue;
                $id = (int) $request->input($field);
                $exists = $field === 'user_id'
                    ? DB::table('users')->where('id', $id)->whereNull('deleted_at')->whereExists(fn($q)=>$q->selectRaw('1')->from('company_user')->whereColumn('company_user.user_id','users.id')->where('company_user.company_id',$company))->exists()
                    : DB::table('products')->where('id',$id)->where('company_id',$company)->whereNull('deleted_at')->exists();
                if (!$exists) return $this->invalid([$field=>['المرشح غير متاح داخل شركة التقرير.']]);
            }
            $allowedQuery = DB::table('branches')->where('company_id',$company)->whereNull('deleted_at');
            if (!$manager) $allowedQuery->whereIn('id',$identity->getAllowedBranchIds());
            $allowed = $allowedQuery->pluck('id')->map(fn($id)=>(int)$id)->all();
            $selected = $request->hasHeader('X-Branch-Id') ? $request->header('X-Branch-Id')
                : (($root && $company !== (int)$identity->active_company_id) ? 'all' : ($branch ?? $identity->branch_id ?? ($manager ? 'all' : ($allowed[0] ?? null))));
            if ($selected !== 'all' && (!is_scalar($selected) || !ctype_digit((string)$selected) || !in_array((int)$selected,$allowed,true))) return $this->deny(403);
            if (!$manager && !$allowed) return $this->deny(403);

            $identity->active_company_id = $company;
            // Drop copied tenant relations as well as permissions before reading the selected company.
            $identity->setRelations([]);
            $guard->setUser($identity); $request->setUserResolver(fn()=>$identity);
            setPermissionsTeamId($company); config(['app.active_branch_id'=>$selected]);
            $request->headers->set('X-HWNIX-COMPANY',(string)$company);
            $request->merge(['company_id'=>$company]);
            $request->attributes->set(self::CONTEXT,$company);
            $response = $next($request);
            $response->headers->set('Cache-Control','private, no-store');
            return $response;
        } finally {
            $guard->setUser($user); $request->setUserResolver($resolver);
            setPermissionsTeamId($team); config(['app.active_branch_id'=>$branch]);
            $request->query->replace($query); $request->request->replace($body);
            if ($header === null) $request->headers->remove('X-HWNIX-COMPANY');
            else $request->headers->set('X-HWNIX-COMPANY',$header);
            $request->attributes->remove(self::CONTEXT);
        }
    }

    private function deny(int $status): JsonResponse
    {
        return new JsonResponse(['status'=>false,'message'=>'لا يمكن الوصول إلى التقرير بالسياق المطلوب.'],$status,['Cache-Control'=>'private, no-store']);
    }
    private function invalid(array $errors): JsonResponse
    {
        return new JsonResponse(['status'=>false,'message'=>'فلاتر التقرير غير صالحة.','errors'=>$errors],422,['Cache-Control'=>'private, no-store']);
    }
}
