<?php
namespace Modules\AiPlatform\Services;

use App\Services\SaaS\FeatureAccessService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TextGenerationAccess
{
    public const FEATURE = 'ai_text_generation';

    public function company(Request $request): int
    {
        $user = $request->user();
        if (!$user) $this->deny('يجب تسجيل الدخول.', 401);
        $companyId = (int) $user->active_company_id;
        if ($companyId <= 0) $this->deny('اختر شركة نشطة أولاً.', 403);
        // Payloads and mobile headers must not select a different tenant.
        foreach ([$request->input('company_id'), $request->header('X-HWNIX-COMPANY')] as $selected) {
            if ($selected !== null && (!is_scalar($selected) || !ctype_digit((string) $selected) || (int) $selected !== $companyId)) {
                $this->deny('استخدم سياق الشركة النشطة المصرح به.', 403);
            }
        }
        if (!$user->checkPermissionTo(perm_key('admin.super')) && !DB::table('company_user')
            ->where('user_id', $user->id)->where('company_id', $companyId)->where('status', 'active')->exists()) {
            $this->deny('ليس لديك صلاحية للوصول إلى هذه الشركة.', 403);
        }
        return $companyId;
    }

    public function enabled(int $companyId): bool
    {
        return FeatureAccessService::hasAccess($companyId, self::FEATURE);
    }

    private function deny(string $message, int $status): never
    {
        throw new HttpResponseException(response()->json(['success' => false, 'message' => $message], $status));
    }
}
