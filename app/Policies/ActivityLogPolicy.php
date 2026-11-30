<?php
namespace App\Policies;

use App\Models\User;

/** يحدد مستوى قراءة السجل، ولا يمنح أي صلاحية كتابة أو تراجع. */
final class ActivityLogPolicy
{
    public function level(User $user): ?string
    {
        foreach (['admin.super', 'admin.company', 'activity_logs.view_all'] as $permission) {
            if ($user->checkPermissionTo(perm_key($permission))) return 'all';
        }
        if ($user->checkPermissionTo(perm_key('activity_logs.view_children'))) return 'children';
        if ($user->checkPermissionTo(perm_key('activity_logs.view_self'))) return 'self';
        return null;
    }
}
