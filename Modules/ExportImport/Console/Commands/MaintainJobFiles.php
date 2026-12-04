<?php

namespace Modules\ExportImport\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\ExportImport\Services\JobFileMaintenance;

class MaintainJobFiles extends Command
{
    protected $signature = 'export-import:files {operation : migrate or prune} {--id= : One job ID} {--days=30 : Private file retention, at least 7 days} {--orphans : Prune unreferenced private files only} {--apply : Perform changes; default is dry-run}';
    protected $description = 'Check or maintain private job files; requires quiesced old workers and a verified backup before applying.';

    public function handle(JobFileMaintenance $maintenance): int
    {
        $operation = $this->argument('operation');
        if (!in_array($operation, ['migrate', 'prune'], true) || !ctype_digit((string) $this->option('days'))
            || (int) $this->option('days') < 7 || ($this->option('id') !== null && (!ctype_digit((string) $this->option('id')) || (int) $this->option('id') < 1))) {
            $this->error('Invalid operation, ID or retention.'); return self::FAILURE;
        }
        $failed = false;
        if ($this->option('orphans')) {
            if ($operation !== 'prune' || $this->option('id')) { $this->error('Orphans require prune without --id.'); return self::FAILURE; }
            try {
                $result = $maintenance->pruneOrphans((int) $this->option('days'), (bool) $this->option('apply'));
                $this->line('orphans='.$result['orphans'].' applied='.(int) $result['applied']);
                return self::SUCCESS;
            } catch (\Throwable) { $this->error('Private orphan cleanup failed.'); return self::FAILURE; }
        }
        $query = DB::table('export_import_jobs')->orderBy('id');
        if ($this->option('id')) $query->where('id', (int) $this->option('id'));
        $query->chunkById(50, function ($jobs) use ($maintenance, $operation, &$failed) {
            foreach ($jobs as $job) {
                try {
                    $result = $operation === 'migrate' ? $maintenance->migrate($job->id, (bool) $this->option('apply'))
                        : $maintenance->prune($job->id, (int) $this->option('days'), (bool) $this->option('apply'));
                    $this->line('job='.$job->id.' result='.$result);
                    if (in_array($result, ['shared_source', 'cleanup_pending'], true)) $failed = true;
                } catch (\Throwable) {
                    $this->error('job='.$job->id.' maintenance_failed; inspect the private file and DB reference.');
                    $failed = true;
                }
            }
        });
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
