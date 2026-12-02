<?php
namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\{Auth, DB};

/** Shared object authorization for invoice details and PDF, before relations or rendering. */
final class InvoiceReadAccess
{
    public function find(string $model, mixed $id): Model|JsonResponse
    {
        $user = Auth::user();
        if (!$user) return $this->deny(401);
        if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1) return $this->deny(404);
        setPermissionsTeamId($user->active_company_id ?: null);
        $user->unsetRelation('permissions')->unsetRelation('roles');
        // Branch authorization is explicit here; retain soft-delete and all other scopes.
        $invoice = $model::query()->withoutGlobalScope('branch_filter')->find($id);
        if (!$invoice) return $this->deny(404);
        if (!$this->canRead($user, $invoice)) return $this->deny(404);
        return $invoice;
    }

    private function canRead(User $user, Model $invoice): bool
    {
        $company = (int) $invoice->company_id;
        if (!$company || !DB::table('companies')->where('id', $company)->whereNull('deleted_at')->exists()) return false;
        $root = $user->checkPermissionTo(perm_key('admin.super'));
        $manager = $root || $user->checkPermissionTo(perm_key('admin.company'));
        $staff = $root || $user->isStaffOrAdmin();
        // Customer ownership is an explicit separate path; staff never falls back to it.
        if (!$staff) {
            if ((int) $invoice->user_id !== (int) $user->id) return false;
        } else {
            if ((!$root || $user->active_company_id) && (int) $user->active_company_id !== $company) return false;
            if (!$root && !DB::table('company_user')->where('company_id', $company)->where('user_id', $user->id)->where('status', 'active')->exists()) return false;
            if (!$manager && !$user->checkPermissionTo(perm_key('invoices.view_all'))) {
                $creator = (int) $invoice->created_by;
                if ($user->checkPermissionTo(perm_key('invoices.view_children'))) {
                    if (!$this->isDescendant($company, (int) $user->id, $creator)) return false;
                } elseif (!$user->checkPermissionTo(perm_key('invoices.view_self')) || $creator !== (int) $user->id) return false;
            }
        }
        $branch = $invoice->branch_id;
        if ($branch !== null && !DB::table('branches')->where('id', $branch)->where('company_id', $company)->whereNull('deleted_at')->exists()) return false;
        $selected = request()->hasHeader('X-Branch-Id') ? request()->header('X-Branch-Id') : ($staff ? config('app.active_branch_id') : null);
        if ($selected !== null && $selected !== 'all' && (!is_scalar($selected) || !ctype_digit((string) $selected) || (int) $selected < 1 || $branch === null || (int) $selected !== (int) $branch)) return false;
        if ($staff && !$manager && !in_array((int) $branch, array_map('intval', $user->getAllowedBranchIds()), true)) return false;
        return true;
    }

    private function isDescendant(int $company, int $actor, int $target): bool
    {
        $members = DB::table('company_user')->where('company_id', $company)->where('status', 'active')->get(['user_id', 'created_by']);
        $children = [];
        foreach ($members as $member) $children[(int) $member->created_by][] = (int) $member->user_id;
        $seen = [$actor => true]; $queue = [$actor];
        while ($queue) foreach ($children[array_pop($queue)] ?? [] as $id) {
            if (!isset($seen[$id])) { $seen[$id] = true; $queue[] = $id; }
        }
        return isset($seen[$target]);
    }

    private function deny(int $status): JsonResponse
    {
        return new JsonResponse(['status' => false, 'message' => $status === 401 ? 'يتطلب المصادقة.' : 'الفاتورة غير متاحة.'], $status, ['Cache-Control' => 'private, no-store']);
    }
}
