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
use Modules\ExportImport\Services\{ImportSummary, JobFiles, JobLease};

class PrivateImportJob implements ShouldQueue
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
            $job = JobLease::claim($this->jobId, 'import', $owner);
            if (!$job) {
                // A duplicate delivery may be retried; completed jobs must simply stop.
                if ($this->job && DB::table('export_import_jobs')->where('id', $this->jobId)->where('status', 'processing')->exists()) $this->release(130);
                return;
            }
        } catch (\Throwable) { throw new \RuntimeException('Import claim failed; job '.$this->jobId); }
        $file = null;
        try {
            $code = $job->model_type !== 'products' ? 'unsupported_type'
                : (!$job->input_sha256 ? 'legacy_import_requires_review' : null);
            if ($code) {
                JobLease::finish($job->id, $owner, ['status' => 'failed', 'errors' => json_encode(['error_code' => $code])]);
                return;
            }
            if (!$job->branch_id || !DB::table('branches')->where('id', $job->branch_id)
                ->where('company_id', $job->company_id)->whereNull('deleted_at')->exists()) {
                JobLease::finish($job->id, $owner, ['status' => 'failed', 'errors' => json_encode(['error_code' => 'invalid_branch'])]);
                return;
            }
            if (JobFiles::disk($job) !== 'local') throw new \RuntimeException('file_unavailable');
            $file = Storage::disk('local')->readStream($job->file_path);
            if (!is_resource($file)) throw new \RuntimeException('file_unavailable');
            // Hash and read the same open private file. Never accept a replacement on retry.
            $hash = hash_init('sha256'); hash_update_stream($hash, $file);
            if (!hash_equals($job->input_sha256, hash_final($hash))) throw new \RuntimeException('file_changed');
            rewind($file);
            $size = max(1, (int) fstat($file)['size']);
            if (fread($file, 3) !== "\xEF\xBB\xBF") rewind($file);
            if (fgetcsv($file, 0, ',', '"', '') === false) throw new \RuntimeException('file_unavailable');
            $number = 0; $lastUpdate = microtime(true);
            while (($row = fgetcsv($file, 0, ',', '"', '')) !== false) {
                $this->processRow($job, $owner, ++$number, $row);
                if ($number % 50 === 0 || microtime(true) - $lastUpdate >= 5) {
                    $summary = ImportSummary::forJob($job->id);
                    $updated = JobLease::owned($job->id, $owner)->update(['progress' => min(99, (int) (ftell($file) / $size * 100)),
                        'errors' => json_encode($summary), 'lease_expires_at' => now()->addSeconds(JobLease::SECONDS), 'updated_at' => now()]);
                    if (!$updated) throw new \RuntimeException('lease_lost');
                    $lastUpdate = microtime(true);
                }
            }
            $summary = ImportSummary::forJob($job->id);
            JobLease::finish($job->id, $owner, ['status' => $summary['success_count'] > 0 ? 'completed' : 'failed',
                'progress' => 100, 'errors' => json_encode($summary)]);
        } catch (\Throwable $e) {
            $code = in_array($e->getMessage(), ['file_changed', 'file_unavailable'], true) ? $e->getMessage() : 'import_failed';
            try { $summary = ImportSummary::forJob($job->id, $code); }
            catch (\Throwable) { $summary = ['error_code' => $code]; }
            try { JobLease::finish($job->id, $owner, ['status' => 'failed', 'errors' => json_encode($summary)]); }
            catch (\Throwable) { /* Keep the lease for safe expiry if the database is unavailable. */ }
            // Queue logs must not receive SQL, CSV data, credentials or a chained raw exception.
            throw new \RuntimeException('Import processing failed; job '.$job->id);
        } finally { if (is_resource($file)) fclose($file); }
    }

    protected function processRow(object $job, string $owner, int $number, array $row): void
    {
        $fingerprint = hash('sha256', serialize($row));
        DB::transaction(function () use ($job, $owner, $number, $row, $fingerprint) {
            $locked = JobLease::owned($job->id, $owner)->lockForUpdate()->first();
            if (!$locked) throw new \RuntimeException('lease_lost');
            $existing = DB::table('import_row_results')->where('job_id', $job->id)->where('row_number', $number)->first();
            if ($existing) {
                if (!hash_equals($existing->fingerprint, $fingerprint)) throw new \RuntimeException('file_changed');
                return;
            }
            $name = is_string($row[1] ?? null) ? trim($row[1]) : '';
            $valid = $name !== '' && mb_check_encoding($name, 'UTF-8') && mb_strlen($name) <= 255
                && mb_check_encoding((string) ($row[2] ?? ''), 'UTF-8')
                && strlen((string) ($row[2] ?? '')) <= 60000 && count($row) <= 4;
            $product = null;
            $error = $valid ? null : 'invalid_row';
            if ($valid) {
                // Deterministic per job/logical CSV row, bounded length and no suffix probes.
                $prefix = preg_replace('/[^\p{Arabic}a-z0-9\s-]/u', '', mb_strtolower($name));
                $prefix = preg_replace('/\s+/u', '-', trim($prefix)) ?: 'product';
                $slug = mb_strcut($prefix, 0, 150, 'UTF-8').'-i'.$job->id.'-r'.$number;
                for ($attempt = 0; $attempt < 3; ++$attempt) {
                    $candidate = $slug.($attempt ? '-'.substr(hash('sha256', $job->id.':'.$number.':'.$attempt), 0, 12) : '');
                    try {
                        // Savepoint keeps duplicate-key failures local to this candidate.
                        $product = DB::transaction(fn () => DB::table('products')->insertGetId([
                            'name' => $name, 'slug' => $candidate, 'desc' => $row[2] ?? null,
                            'active' => in_array($row[3] ?? '', ['نعم', '1', 'yes'], true) ? 1 : 0,
                            'featured' => 0, 'returnable' => 1, 'category_id' => null, 'brand_id' => null,
                            'company_id' => $job->company_id, 'created_by' => $job->created_by,
                            'created_at' => now(), 'updated_at' => now(),
                        ]));
                        break;
                    } catch (\Illuminate\Database\QueryException $e) {
                        $duplicate = ($e->errorInfo[1] ?? null) === 1062 || ($e->errorInfo[0] ?? null) === '23505'
                            || (($e->errorInfo[1] ?? null) === 19 && str_contains($e->getMessage(), 'UNIQUE constraint failed: products.slug'));
                        if (!$duplicate) throw $e;
                    }
                }
                if (!$product) { $valid = false; $error = 'slug_conflict'; }
            }
            DB::table('import_row_results')->insert(['job_id' => $job->id, 'row_number' => $number,
                'fingerprint' => $fingerprint, 'status' => $valid ? 'completed' : 'failed', 'product_id' => $product,
                'error_code' => $error, 'created_at' => now(), 'updated_at' => now()]);
        }, 3);
    }

    public function failed(?\Throwable $exception): void
    {
        try {
            // Laravel creates a fresh instance here. Never clear another worker's live lease.
            DB::table('export_import_jobs')->where('id', $this->jobId)->where('type', 'import')
                ->where('status', '!=', 'completed')->update(['worker_failure_at' => now()]);
            DB::table('export_import_jobs')->where('id', $this->jobId)->where('type', 'import')
                ->whereNotIn('status', ['completed'])->where(function ($q) {
                    $q->whereNull('lease_owner')->orWhere('lease_expires_at', '<=', now());
                })->update(['status' => 'failed', 'lease_owner' => null, 'lease_expires_at' => null,
                    'errors' => json_encode(ImportSummary::forJob($this->jobId, 'worker_failed')), 'updated_at' => now()]);
        } catch (\Throwable) {
            try { \Illuminate\Support\Facades\Log::warning('import.failure_recording_unavailable', ['job_id' => $this->jobId]); }
            catch (\Throwable) {}
        }
    }
}
