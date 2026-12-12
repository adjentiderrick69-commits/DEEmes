<?php
declare(strict_types=1);

namespace App\Services;

final class SecurityService
{
    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        if ($token === null || $token === '' || empty($_SESSION['csrf_token'])) {
            return false;
        }
        return hash_equals((string) $_SESSION['csrf_token'], $token);
    }

    public static function hashPassword(string $secret): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($secret, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost' => 4,
                'threads' => 2,
            ]);
        }
        return password_hash($secret, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public static function verifyPassword(string $secret, string $hash): bool
    {
        if ($hash === '') {
            return false;
        }
        return password_verify($secret, $hash);
    }

    public static function hashToken(string $rawToken): string
    {
        return hash_hmac('sha256', $rawToken, (string) app_config('app.key'));
    }

    public static function generateToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function generateUuidV4(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public static function sanitizePlainText(string $input, int $maxLength = 4000): string
    {
        $clean = str_replace("\0", '', $input);
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $clean) ?? $clean;
        $clean = trim($clean);
        if (mb_strlen($clean, 'UTF-8') > $maxLength) {
            $clean = mb_substr($clean, 0, $maxLength, 'UTF-8');
        }
        return $clean;
    }

    public static function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
