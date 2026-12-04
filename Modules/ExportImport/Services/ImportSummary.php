<?php

namespace Modules\ExportImport\Services;

use Illuminate\Support\Facades\DB;

final class ImportSummary
{
    public const SAMPLE_LIMIT = 20;
    public const REASONS = [
        'invalid_row' => 'اسم المنتج أو تنسيق السجل غير صالح.',
        'slug_conflict' => 'تعذر تخصيص رابط فريد للمنتج.',
    ];

    public static function forJob(int $id, ?string $code = null): array
    {
        $rows = DB::table('import_row_results')->where('job_id', $id);
        $counts = (clone $rows)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $sample = (clone $rows)->where('status', 'failed')->orderBy('row_number')->limit(self::SAMPLE_LIMIT)
            ->get(['row_number', 'error_code'])->map(fn ($row) => [
                'row' => (int) $row->row_number,
                'reason' => self::REASONS[$row->error_code] ?? 'تعذرت معالجة السجل.',
            ])->all();
        return ['success_count' => (int) ($counts['completed'] ?? 0), 'failed_count' => (int) ($counts['failed'] ?? 0),
            'failed_details' => $sample, 'details_truncated' => (int) ($counts['failed'] ?? 0) > count($sample),
            'error_code' => $code];
    }

    /** Also bounds historical records that may contain raw CSV, SQL or traces. */
    public static function safe(mixed $errors): ?array
    {
        if (!is_array($errors)) return null;
        $sample = [];
        foreach (array_slice((array) ($errors['failed_details'] ?? []), 0, self::SAMPLE_LIMIT) as $row) {
            if (is_array($row) && isset($row['row']) && is_numeric($row['row'])) {
                $reason = in_array($row['reason'] ?? '', self::REASONS, true) ? $row['reason'] : 'تعذرت معالجة السجل.';
                $sample[] = ['row' => max(1, (int) $row['row']), 'reason' => $reason];
            }
        }
        $allowed = ['unsupported_type', 'invalid_branch', 'file_changed', 'legacy_import_requires_review',
            'import_failed', 'export_failed', 'worker_failed', 'file_unavailable'];
        return ['success_count' => max(0, (int) ($errors['success_count'] ?? 0)),
            'failed_count' => max(0, (int) ($errors['failed_count'] ?? 0)), 'failed_details' => $sample,
            'details_truncated' => (bool) ($errors['details_truncated'] ?? false),
            'error_code' => in_array($errors['error_code'] ?? '', $allowed, true) ? $errors['error_code'] : null];
    }
}
