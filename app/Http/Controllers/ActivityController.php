<?php
namespace App\Http\Controllers;

use App\Http\Resources\ActivityLogResource;
use App\Services\ActivityLogReader;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\Validator;
use Illuminate\Database\Eloquent\Relations\Relation;

/** يقرأ سجلات النشاط من استعلام مفوض واحد ويحافظ على عقد الترقيم والكيان القديم. */
class ActivityController extends Controller
{
    private const EXPORT_LIMIT = 5000;
    private const LEGACY_INVOICE_LIMIT = 100;

    public function __construct(private ActivityLogReader $reader) {}

    private function validateFilters(Request $request, array $extra = []): ?JsonResponse
    {
        $validator = Validator::make($request->all(), array_merge([
            'user_id' => 'nullable|integer|min:1', 'subject_type' => 'nullable|string|max:255',
            'subject_id' => 'nullable|integer|min:1', 'action' => 'nullable|string|max:50',
            'date_from' => 'nullable|date', 'date_to' => 'nullable|date|after_or_equal:date_from',
            'created_at_from' => 'nullable|date', 'created_at_to' => 'nullable|date|after_or_equal:created_at_from',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
            'search' => 'nullable|string|max:500', 'sort_by' => 'nullable|in:id,created_at,action,model,user_id',
            'sort_order' => 'nullable|in:asc,desc',
        ], $extra));
        return $validator->fails() ? new JsonResponse(['status' => false, 'message' => 'فلاتر السجل غير صالحة.', 'errors' => $validator->errors()], 422) : null;
    }

    public function index(Request $request): JsonResponse
    {
        if ($error = $this->validateFilters($request)) return $error;
        $query = $this->reader->query($request);
        if ($request->filled('user_id')) $this->filterActor($query, $request->integer('user_id'));
        if ($request->filled('action')) $query->where('activity_logs.action', $request->input('action'));
        if ($request->filled('subject_type')) $query->whereIn('activity_logs.model', $this->types($request->input('subject_type')));
        if ($request->filled('subject_id')) $query->where('activity_logs.row_id', $request->integer('subject_id'));
        foreach (['date_from' => '>=', 'date_to' => '<='] as $field => $operator) {
            $alias = $field === 'date_from' ? 'created_at_from' : 'created_at_to';
            if ($value = $request->input($field, $request->input($alias))) $query->whereDate('activity_logs.created_at', $operator, $value);
        }
        if ($request->filled('search')) {
            $term = '%'.$request->input('search').'%';
            $query->where(fn ($q) => $q->where('activity_logs.description', 'LIKE', $term)
                ->orWhere('activity_logs.ip_address', 'LIKE', $term)->orWhere('activity_logs.action', 'LIKE', $term));
        }
        $query->orderBy('activity_logs.'.$request->input('sort_by', 'created_at'), $request->input('sort_order', 'desc'));
        if ($request->input('sort_by', 'created_at') !== 'id') $query->orderBy('activity_logs.id', $request->input('sort_order', 'desc'));
        return api_success(ActivityLogResource::collection($query->paginate($request->integer('per_page', 50))), 'تم جلب سجلات النشاط بنجاح.');
    }

    public function show(Request $request, $id): JsonResponse
    {
        $activity = $this->reader->query($request)->where('activity_logs.id', $id)->first();
        if (!$activity) return new JsonResponse(['status' => false, 'message' => 'السجل غير متاح.'], 404);
        return api_success(new ActivityLogResource($activity), 'تم جلب تفاصيل السجل بنجاح.');
    }

    public function forSubject(Request $request): JsonResponse
    {
        if ($error = $this->validateFilters($request, ['subject_type' => 'required|string|max:255', 'subject_id' => 'required|integer|min:1'])) return $error;
        $rows = $this->reader->query($request)->whereIn('activity_logs.model', $this->types($request->input('subject_type')))
            ->where('activity_logs.row_id', $request->integer('subject_id'))->orderByDesc('activity_logs.created_at')->orderByDesc('activity_logs.id')->paginate($request->integer('per_page', 50));
        return api_success(ActivityLogResource::collection($rows), 'تم جلب سجلات النشاط لهذا العنصر.');
    }

    public function userActivity($userId, Request $request): JsonResponse
    {
        if ($error = $this->validateFilters($request)) return $error;
        $rows = $this->filterActor($this->reader->query($request), $userId)
            ->orderByDesc('activity_logs.created_at')->orderByDesc('activity_logs.id')->paginate($request->integer('per_page', 50));
        return api_success(ActivityLogResource::collection($rows), 'تم جلب سجلات نشاط المستخدم.');
    }

    public function invoiceActivities($invoiceId, Request $request): JsonResponse
    {
        if ($error = $this->validateFilters($request)) return $error;
        // Keep the existing small-list contract; clients opt into the standard paginated envelope.
        $query = $this->reader->query($request)->whereIn('activity_logs.model', array_unique(array_merge(
            $this->types('App\\Models\\Invoice'), $this->types('Modules\\Sales\\Models\\Invoice'))))
            ->where('activity_logs.row_id', $invoiceId)->orderByDesc('activity_logs.created_at')->orderByDesc('activity_logs.id');
        if ($request->filled('page') || $request->filled('per_page')) {
            $rows = $query->paginate($request->integer('per_page', 50));
        } else {
            $rows = $query->limit(self::LEGACY_INVOICE_LIMIT + 1)->get();
            if ($rows->count() > self::LEGACY_INVOICE_LIMIT) {
                return new JsonResponse(['status' => false, 'message' => 'استخدم page وper_page لقراءة سجل الفاتورة على صفحات.',
                    'errors' => ['per_page' => ['Pagination is required above 100 events.']]], 422);
            }
        }
        return api_success(ActivityLogResource::collection($rows), 'تم جلب سجلات نشاط الفاتورة.');
    }

    public function export(Request $request)
    {
        if ($error = $this->validateFilters($request, ['date_from' => 'required|date', 'date_to' => 'required|date|after_or_equal:date_from', 'format' => 'nullable|in:csv,excel'])) return $error;
        $query = $this->reader->query($request)->whereBetween('activity_logs.created_at', [$request->input('date_from'), $request->input('date_to')]);
        // Bounded preflight before sending headers; the ID cutoff excludes later inserts.
        $ids = (clone $query)->reorder()->orderBy('activity_logs.id')->limit(self::EXPORT_LIMIT + 1)->pluck('activity_logs.id');
        if ($ids->count() > self::EXPORT_LIMIT) {
            return new JsonResponse(['status' => false, 'message' => 'قلل الفترة الزمنية: الحد الأقصى للتصدير التفاعلي 5000 سجل.',
                'errors' => ['date_to' => ['Interactive exports are limited to 5000 events.']]], 422);
        }
        $query->where('activity_logs.id', '<=', $ids->max() ?? 0)->reorder()->orderBy('activity_logs.id')
            ->select('activity_logs.id', 'activity_logs.action', 'activity_logs.description', 'activity_logs.model',
                'activity_logs.row_id', 'activity_logs.created_at', 'activity_logs.ip_address',
                'activity_actor.id as actor_id', 'activity_actor.nickname as actor_nickname', 'activity_actor.full_name as actor_name');

        if ($request->input('format', 'csv') === 'excel') {
            return \Maatwebsite\Excel\Facades\Excel::download(new \App\Exports\ActivityLogsExport(clone $query), 'activity_logs.xlsx');
        }
        return response()->stream(function () use ($query, $request) {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['ID', 'User', 'Action', 'Description', 'Subject', 'Date']);
            foreach ($query->lazyById(250, 'activity_logs.id', 'id') as $row) {
                $data = (new ActivityLogResource($row))->resolve($request);
                fputcsv($file, [$data['id'], $data['user']['name'] ?? 'System', $data['action'], $data['description'],
                    $data['model'] ? class_basename($data['model']).' #'.$data['row_id'] : '-', $data['created_at']]);
            }
            fclose($file);
        }, 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="activity_logs.csv"', 'Cache-Control' => 'private, no-store']);
    }

    private function filterActor($query, $id)
    {
        return $query->where(fn ($q) => $q->where('activity_logs.user_id', $id)
            ->orWhere(fn ($q) => $q->whereNull('activity_logs.user_id')->where('activity_logs.created_by', $id)));
    }

    private function types(string $type): array
    {
        $map = Relation::morphMap();
        $class = $map[$type] ?? $type;
        return array_values(array_unique(array_merge([$type, $class], array_keys($map, $class, true))));
    }
}
