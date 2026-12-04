<?php

namespace Modules\ExportImport\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\ExportImport\Services\JobLease;

class PrivateExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;
    public int $timeout = 90;
    public int $backoff = 130;

    public function __construct(protected int $jobId) {}

    public function handle(): void
    {
        $owner = (string) Str::uuid();
        try {
            $job = JobLease::claim($this->jobId, 'export', $owner);
            if (!$job) {
                if ($this->job && DB::table('export_import_jobs')->where('id', $this->jobId)->where('status', 'processing')->exists()) $this->release(130);
                return;
            }
        } catch (\Throwable) { throw new \RuntimeException('Export claim failed; job '.$this->jobId); }
        $file = null; $path = null; $published = false;
        try {
            $code = $job->model_type !== 'products' ? 'unsupported_type' : null;
            if (!$code && (!$job->branch_id || !DB::table('branches')->where('id', $job->branch_id)
                ->where('company_id', $job->company_id)->whereNull('deleted_at')->exists())) $code = 'invalid_branch';
            if ($code) {
                JobLease::finish($job->id, $owner, ['status' => 'failed', 'errors' => json_encode(['error_code' => $code])]);
                return;
            }
            $disk = Storage::disk('local');
            $directory = 'exports/'.$job->company_id;
            if (!$disk->makeDirectory($directory)) throw new \RuntimeException('storage_failed');
            $path = $directory.'/products_'.$job->id.'_'.$owner.'.csv';
            $file = fopen($disk->path($path), 'xb');
            if (!is_resource($file) || fwrite($file, "\xEF\xBB\xBF") !== 3) throw new \RuntimeException('storage_failed');
            $this->writeRow($file, ['ID', 'الاسم', 'الوصف', 'مفعل']);
            // Company-wide catalog; captured branch scopes access, not product ownership.
            $query = DB::table('products')->where('company_id', $job->company_id);
            $total = max(1, (clone $query)->count()); $processed = 0;
            $query->orderBy('id')->chunkById(100, function ($products) use ($job, $owner, $file, $total, &$processed) {
                foreach ($products as $product) {
                    $this->writeRow($file, [$product->id, $product->name, $product->desc ?? '', $product->active ? 'نعم' : 'لا']);
                    ++$processed;
                }
                if (!JobLease::owned($job->id, $owner)->update(['progress' => min(99, (int) ($processed / $total * 100)),
                    'lease_expires_at' => now()->addSeconds(JobLease::SECONDS), 'updated_at' => now()])) throw new \RuntimeException('lease_lost');
            });
            if (!fflush($file)) throw new \RuntimeException('storage_failed');
            fclose($file); $file = null;
            $published = JobLease::owned($job->id, $owner)->update(['status' => 'completed', 'progress' => 100,
                'file_path' => $path, 'file_disk' => 'local', 'errors' => null,
                'lease_owner' => null, 'lease_expires_at' => null, 'worker_failure_at' => null, 'updated_at' => now()]) === 1;
            if (!$published) throw new \RuntimeException('lease_lost');
        } catch (\Throwable $e) {
            try { JobLease::finish($job->id, $owner, ['status' => 'failed', 'errors' => json_encode(['error_code' => 'export_failed'])]); }
            catch (\Throwable) { /* Recovery must wait for the database and lease expiry. */ }
            throw new \RuntimeException('Export processing failed; job '.$job->id);
        } finally {
            if (is_resource($file)) fclose($file);
            if ($path && !$published) { try { Storage::disk('local')->delete($path); } catch (\Throwable) {} }
        }
    }

    private function writeRow($file, array $row): void
    {
        if (fputcsv($file, $row, ',', '"', '') === false) throw new \RuntimeException('storage_failed');
    }

    public function failed(?\Throwable $exception): void
    {
        try {
            DB::table('export_import_jobs')->where('id', $this->jobId)->where('type', 'export')
                ->where('status', '!=', 'completed')->update(['worker_failure_at' => now()]);
            DB::table('export_import_jobs')->where('id', $this->jobId)->where('type', 'export')->where('status', '!=', 'completed')
                ->where(function ($q) { $q->whereNull('lease_owner')->orWhere('lease_expires_at', '<=', now()); })
                ->update(['status' => 'failed', 'lease_owner' => null, 'lease_expires_at' => null,
                    'errors' => json_encode(['error_code' => 'worker_failed']), 'updated_at' => now()]);
        } catch (\Throwable) {
            try { \Illuminate\Support\Facades\Log::warning('export.failure_recording_unavailable', ['job_id' => $this->jobId]); }
            catch (\Throwable) {}
        }
    }
}
