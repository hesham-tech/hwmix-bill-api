<?php
namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class IdempotencyFingerprint
{
    public static function make(Request $request): string
    {
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();
        $permissions = method_exists($request->user(), 'getAllPermissions')
            ? $request->user()->getAllPermissions()->pluck('name')->sort()->values()->all() : [];
        $raw = $request->isJson() || $body || $request->allFiles() ? null : hash('sha256', $request->getContent());
        // Invalid JSON must not collapse to the same empty parsed request.
        if ($request->isJson()) {
            json_decode($request->getContent());
            if (json_last_error() !== JSON_ERROR_NONE) $raw = hash('sha256', $request->getContent());
        }
        $data = [
            'query' => self::normalize($request->query->all()),
            'body' => self::normalize($body), 'files' => self::normalize($request->allFiles()),
            'raw' => $raw, 'permissions' => $permissions,
            'branch' => (string) (config('app.active_branch_id') ?? $request->user()->branch_id ?? ''),
            'branch_header' => $request->header('X-Branch-Id'),
        ];
        return hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), hash_hkdf('sha256', Crypt::getKey(), 32, 'hwnix-idempotency-fingerprint-v3'));
    }
    private static function normalize(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 64) throw new \InvalidArgumentException('Input nesting exceeds fingerprint limit.');
        if ($value instanceof UploadedFile) {
            $hash = hash_file('sha256', $value->getPathname());
            if ($hash === false) throw new \InvalidArgumentException('Cannot fingerprint uploaded content.');
            return ['name'=>$value->getClientOriginalName(), 'type'=>$value->getClientMimeType(), 'sha256'=>$hash];
        }
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value);
        foreach ($value as $key=>$item) $value[$key] = self::normalize($item, $depth + 1);
        return $value;
    }
}
