<?php

namespace Modules\ExportImport\Services;

use Illuminate\Support\Facades\DB;

final class JobLease
{
    public const SECONDS = 120;

    public static function claim(int $id, string $type, string $owner): ?object
    {
        return DB::transaction(function () use ($id, $type, $owner) {
            $job = DB::table('export_import_jobs')->where('id', $id)->where('type', $type)
                ->whereNull('deleted_at')->lockForUpdate()->first();
            if (!$job || $job->status === 'completed' || ($job->status === 'failed' && $job->progress >= 100)) return null;
            if ($job->lease_owner && $job->lease_expires_at && $job->lease_expires_at > now()->toDateTimeString()) return null;
            DB::table('export_import_jobs')->where('id', $id)->update([
                'lease_owner' => $owner, 'lease_expires_at' => now()->addSeconds(self::SECONDS),
                'status' => 'processing', 'worker_failure_at' => null, 'updated_at' => now(),
            ]);
            $job->lease_owner = $owner;
            return $job;
        }, 3);
    }

    public static function owned(int $id, string $owner): \Illuminate\Database\Query\Builder
    {
        return DB::table('export_import_jobs')->where('id', $id)->where('lease_owner', $owner)->whereNull('deleted_at');
    }

    public static function finish(int $id, string $owner, array $values): void
    {
        self::owned($id, $owner)->update($values + ['lease_owner' => null, 'lease_expires_at' => null, 'worker_failure_at' => null, 'updated_at' => now()]);
    }
}
