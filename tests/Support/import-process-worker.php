<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Modules\ExportImport\Jobs\QueuedImportJob;
use Tests\Support\ImportProcessHarness;

[$script, $directory, $database, $port, $mode] = $argv;
$h = new ImportProcessHarness($directory, $database, (int) $port);
$h->db->getConnection()->setEventDispatcher(new \Illuminate\Events\Dispatcher());
if ($mode === 'before_commit') {
    DB::listen(function (QueryExecuted $query) {
        if (str_starts_with($query->sql, 'insert into `import_row_results`')) exit(24);
    });
}
$worker = new class(1, $directory, $mode) extends QueuedImportJob {
    public function __construct(int $id, private string $directory, private string $mode) { parent::__construct($id); }
    protected function processRow(object $job, string $owner, int $number, array $row): void
    {
        parent::processRow($job, $owner, $number, $row);
        if ($number !== 1) return;
        if ($this->mode === 'after_commit') exit(23);
        if ($this->mode === 'hold') {
            file_put_contents($this->directory.'/held', 'ready');
            $deadline = microtime(true) + 20;
            while (!is_file($this->directory.'/release')) {
                if (microtime(true) > $deadline) throw new \RuntimeException('fixture barrier timeout');
                usleep(10000);
            }
        }
    }
};
try { $worker->handle(); echo json_encode(['ok' => true]); }
catch (\Throwable) { echo json_encode(['ok' => false]); }
