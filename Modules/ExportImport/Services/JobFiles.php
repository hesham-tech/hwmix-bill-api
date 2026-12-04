<?php

namespace Modules\ExportImport\Services;

use Illuminate\Support\Facades\Storage;

final class JobFiles
{
    public static function validPath(?string $path): bool
    {
        return is_string($path) && strlen($path) <= 512
            && preg_match('~^(?:imports|exports)/[1-9][0-9]*/[a-zA-Z0-9_.-]+$~D', $path)
            && !str_contains($path, '..');
    }

    public static function disk(object $job): string
    {
        $disk = $job->file_disk ?? 'public';
        if (!in_array($disk, ['local', 'public'], true) || !self::validPath($job->file_path)
            || !str_starts_with($job->file_path, ($job->type === 'import' ? 'imports/' : 'exports/').$job->company_id.'/')) {
            throw new \RuntimeException('invalid_job_file');
        }
        return $disk;
    }

    public static function hash(string $disk, string $path): string
    {
        $stream = Storage::disk($disk)->readStream($path);
        if (!is_resource($stream)) throw new \RuntimeException('file_unavailable');
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            return hash_final($hash);
        } finally { fclose($stream); }
    }
}
