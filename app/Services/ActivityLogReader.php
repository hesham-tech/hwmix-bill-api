<?php
namespace App\Services;

use App\Http\Middleware\EnsureActivityLogAccess;
use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** استعلام موحد لعزل جميع قراءات السجل دون تغيير كاتبيه أو مهام الخلفية. */
final class ActivityLogReader
{
    public function query(Request $request): Builder
    {
        $context = $request->attributes->get(EnsureActivityLogAccess::CONTEXT);
        abort_unless(is_array($context), 403);
        $query = ActivityLog::query()->withoutGlobalScope('branch_filter')
            ->where('activity_logs.company_id', $context['company_id']);
        if ($context['branches'] !== null) {
            $query->whereIn('activity_logs.branch_id', $context['branches']);
        } else {
            // Preserve branchless/historical events, but never accept a branch owned by another company.
            $company = $context['company_id'];
            $query->where(fn ($q) => $q->whereNull('activity_logs.branch_id')->orWhereIn('activity_logs.branch_id',
                DB::table('branches')->select('id')->where('company_id', $company)));
        }
        if ($context['level'] !== 'all') {
            $ids = [$context['actor_id']];
            if ($context['level'] === 'children') $ids = $this->descendants($context['company_id'], $context['actor_id']);
            $query->where(function ($q) use ($ids) {
                $q->whereIn('activity_logs.user_id', $ids)->orWhere(function ($q) use ($ids) {
                    $q->whereNull('activity_logs.user_id')->whereIn('activity_logs.created_by', $ids);
                });
            });
        }
        // Read only display fields: no User serialization, appends, subject hydration or unrelated data.
        return $query->leftJoin('users as activity_actor', 'activity_actor.id', '=', DB::raw('COALESCE(activity_logs.user_id, activity_logs.created_by)'))
            ->select('activity_logs.*', 'activity_actor.id as actor_id', 'activity_actor.nickname as actor_nickname', 'activity_actor.full_name as actor_name');
    }

    private function descendants(int $company, int $actor): array
    {
        $members = DB::table('company_user')->where('company_id', $company)->where('status', 'active')->get(['user_id', 'created_by']);
        $children = [];
        foreach ($members as $member) $children[(int) $member->created_by][] = (int) $member->user_id;
        $seen = [$actor => true]; $queue = [$actor];
        while ($queue) {
            foreach ($children[array_pop($queue)] ?? [] as $id) {
                if (!isset($seen[$id])) { $seen[$id] = true; $queue[] = $id; }
            }
        }
        return array_keys($seen);
    }
}
