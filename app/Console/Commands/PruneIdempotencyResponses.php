<?php
namespace App\Console\Commands;

use App\Services\RequestIdempotency;
use Illuminate\Console\Command;

class PruneIdempotencyResponses extends Command
{
    protected $signature='idempotency:prune-responses {--limit=500}';
    protected $description='Clear expired encrypted receipts while preserving durable attempt tombstones';
    public function handle(RequestIdempotency $service): int
    {
        $limit=filter_var($this->option('limit'),FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) { $this->error('Limit must be 1..1000.');return self::INVALID; }
        $this->info('Receipts cleared: '.$service->pruneExpiredResponses($limit));
        return self::SUCCESS;
    }
}
