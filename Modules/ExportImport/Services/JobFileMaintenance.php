<?php

namespace Modules\ExportImport\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Explicit operator operations; never invoked by requests, workers or migrations. */
final class JobFileMaintenance
{
    public function migrate(int $id, bool $apply = false): string
    {
        $result = DB::transaction(function () use ($id, $apply) {
            $job = DB::table('export_import_jobs')->where('id', $id)->lockForUpdate()->first();
            if (!$job || !$job->file_path) return 'skipped';
            $this->requireIdle($job);
            if ($job->file_disk === 'local') return $job->legacy_public_path ? 'cleanup_pending' : 'private';
            if (JobFiles::disk($job) !== 'public') throw new \RuntimeException('invalid_disk');
            $hash = JobFiles::hash('public', $job->file_path);
            $target = ($job->type === 'import' ? 'imports/' : 'exports/').$job->company_id.'/migrated_'.$id.'_'.$hash.'.csv';
            if (!$apply) return 'would_migrate';
            $local = Storage::disk('local');
            if (!$local->exists($target)) {
                $source = Storage::disk('public')->readStream($job->file_path);
                if (!is_resource($source)) throw new \RuntimeException('source_unavailable');
                try {
                    if (!$local->put($target, $source, ['visibility' => 'private'])) throw new \RuntimeException('copy_failed');
                } catch (\Throwable $e) {
                    $local->delete($target);
                    throw new \RuntimeException('copy_failed');
                } finally { fclose($source); }
            }
            if (!hash_equals($hash, JobFiles::hash('local', $target))) throw new \RuntimeException('checksum_mismatch');
            DB::table('export_import_jobs')->where('id', $id)->update(['file_disk' => 'local',
                'file_path' => $target, 'legacy_public_path' => $job->file_path, 'updated_at' => now()]);
            return 'cleanup_pending';
        }, 3);
        // The private DB reference is committed before deleting its public predecessor.
        if ($apply && $result === 'cleanup_pending') return $this->cleanupPublic($id);
        return $result;
    }

    private function cleanupPublic(int $id): string
    {
        return DB::transaction(function () use ($id) {
            $job = DB::table('export_import_jobs')->where('id', $id)->lockForUpdate()->first();
            $this->requireIdle($job);
            $source = $job->legacy_public_path;
            if (!$source) return 'private';
            if (!JobFiles::validPath($source) || !str_starts_with($source,
                ($job->type === 'import' ? 'imports/' : 'exports/').$job->company_id.'/')) throw new \RuntimeException('invalid_source');
            if (JobFiles::disk($job) !== 'local' || !Storage::disk('local')->exists($job->file_path)) throw new \RuntimeException('private_missing');
            if (DB::table('export_import_jobs')->where('id', '!=', $id)->where('file_path', $source)
                ->where(function ($q) { $q->whereNull('file_disk')->orWhere('file_disk', 'public'); })->exists()) return 'shared_source';
            $public = Storage::disk('public');
            if ($public->exists($source)) {
                if (!hash_equals(JobFiles::hash('public', $source), JobFiles::hash('local', $job->file_path))) throw new \RuntimeException('checksum_mismatch');
                if (!$public->delete($source)) throw new \RuntimeException('public_cleanup_failed');
            }
            DB::table('export_import_jobs')->where('id', $id)->update(['legacy_public_path' => null]);
            return 'migrated';
        }, 3);
    }

    public function prune(int $id, int $days, bool $apply = false): string
    {
        if ($days < 7) throw new \InvalidArgumentException('minimum_retention_7_days');
        return DB::transaction(function () use ($id, $days, $apply) {
            $job = DB::table('export_import_jobs')->where('id', $id)->lockForUpdate()->first();
            if (!$job || !$job->file_path || !in_array($job->status, ['completed', 'failed'], true)
                || !$job->updated_at || $job->updated_at > now()->subDays($days)->toDateTimeString()) return 'skipped';
            $this->requireIdle($job);
            // Failed resumable imports keep their input; explicit abandonment is a separate decision.
            if ($job->type === 'import' && $job->status === 'failed' && $job->input_sha256 && $job->progress < 100) return 'retry_source_retained';
            if ($job->legacy_public_path || JobFiles::disk($job) !== 'local') return 'migrate_first';
            if (!$apply) return 'would_prune';
            if (!Storage::disk('local')->delete($job->file_path)) throw new \RuntimeException('delete_failed');
            DB::table('export_import_jobs')->where('id', $id)->update(['file_path' => null]);
            // Retain the ledger so a late queue delivery cannot create products again.
            return 'pruned';
        }, 3);
    }

    private function requireIdle(object $job): void
    {
        if ($job->status === 'processing' || $job->lease_owner) throw new \RuntimeException('job_not_idle');
    }

    /** Run one maintenance process at a time with old workers quiesced. Private disk only. */
    public function pruneOrphans(int $days, bool $apply = false): array
    {
        if ($days < 7) throw new \InvalidArgumentException('minimum_retention_7_days');
        $disk = Storage::disk('local'); $count = 0;
        $cutoff = now()->subDays($days)->getTimestamp();
        foreach ($disk->getDriver()->listContents('', true) as $entry) {
            if (!$entry->isFile() || !JobFiles::validPath($entry->path()) || ($entry->lastModified() ?? PHP_INT_MAX) >= $cutoff) continue;
            $path = $entry->path();
            $company = (int) explode('/', $path)[1];
            // Retain all possible inputs/outputs of active or pending jobs in this company.
            if (DB::table('export_import_jobs')->where('company_id', $company)->where(function ($q) {
                $q->whereIn('status', ['pending', 'processing'])->orWhereNotNull('lease_owner');
            })->exists()) continue;
            if (DB::table('export_import_jobs')->where('file_path', $path)->where('file_disk', 'local')->exists()) continue;
            if ($apply && !$disk->delete($path)) throw new \RuntimeException('orphan_delete_failed');
            ++$count;
        }
        return ['orphans' => $count, 'applied' => $apply];
    }
}
