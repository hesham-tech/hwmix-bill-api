<?php
return [
    'lock_seconds' => 120,
    'max_processing_seconds' => 90,
    'reply_ttl_seconds' => 86400,
    'max_response_bytes' => 262144,
    // null uses the existing shared cache store. Durable DB claims remain authoritative.
    'cache_store' => null,
    // Test-only escape hatch for an empty disposable ledger; production rollback preserves the table.
    'allow_empty_rollback' => false,
];
