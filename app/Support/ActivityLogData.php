<?php
namespace App\Support;

/** يحجب الحقول الحساسة في اللقطات القديمة والجديدة دون تعديل بيانات التدقيق المخزنة. */
final class ActivityLogData
{
    public static function payload(mixed $value, int $depth = 0): mixed
    {
        if ($value === null) return null;
        if ($depth >= 16) return '[REDACTED]';
        if (is_string($value)) {
            $value = json_decode($value, true);
            if (!is_array($value)) return '[REDACTED]';
        }
        if (!is_array($value)) return '[REDACTED]';
        $data = SensitiveData::redact($value);
        foreach ($data as $key => $item) {
            $name = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $key));
            if (in_array($name, ['key', 'remembertoken', 'cookie', 'setcookie', 'session', 'sessionid', 'pin', 'passphrase'], true)) {
                $data[$key] = '[REDACTED]';
            } elseif (is_string($item) && in_array($name, ['headers', 'request', 'response', 'payload', 'body', 'raw', 'rawbody'], true) && !is_array(json_decode($item, true))) {
                $data[$key] = '[REDACTED]';
            } elseif (is_array($item)) {
                $data[$key] = self::payload($item, $depth + 1);
            } elseif (is_string($item) && is_array(json_decode($item, true))) {
                $data[$key] = self::payload($item, $depth + 1);
            }
        }
        return $data;
    }

    public static function path(?string $url): ?string
    {
        if (!$url) return $url;
        $path = parse_url($url, PHP_URL_PATH);
        return is_string($path) ? $path : null;
    }
}
