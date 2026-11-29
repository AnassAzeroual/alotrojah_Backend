<?php

declare(strict_types=1);

namespace App\Core;

final class Security
{
    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function checkRateLimit(string $actionKey, int $maxRequests = 60, int $decaySeconds = 60): bool
    {
        $dir = (string) Config::get('storage_path') . '/cache/rate_limit';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $file = $dir . '/' . md5($actionKey) . '.json';
        $now = microtime(true);
        $windowStart = $now - $decaySeconds;

        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return false;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }

            $raw = stream_get_contents($handle);
            $data = json_decode((string) $raw, true);
            $requests = is_array($data)
                ? array_filter($data, static fn($ts) => is_numeric($ts) && (float) $ts > $windowStart)
                : [];

            if (count($requests) >= $maxRequests) {
                return false;
            }

            $requests[] = $now;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode(array_values($requests)));
            fflush($handle);

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function sanitizeString(?string $str): string
    {
        if ($str === null) {
            return '';
        }
        return trim(htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
}
