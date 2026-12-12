<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Config\Database;
use App\Services\DeviceService;

final class AuthMiddleware
{
    public static function requireUser(bool $asJson = true): array
    {
        start_secure_session();
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $sessionToken = (string) ($_SESSION['session_token'] ?? '');

        if ($userId <= 0 || $sessionToken === '') {
            self::reject($asJson, 'Authentication required.');
        }

        $pdo = Database::getConnection();
        $session = DeviceService::validateActiveSession($pdo, $userId, $sessionToken);
        if ($session === null) {
            self::clearUserSession();
            self::reject($asJson, 'Your session has expired, been revoked, or this device is restricted.');
        }

        $stmt = $pdo->prepare(
            'SELECT u.id, u.google_id, u.user_code, u.email, u.display_name, u.status,
                    u.is_online, u.last_seen_at, u.created_at,
                    p.avatar_path, p.google_avatar_url, p.bio, p.status_message,
                    p.theme_mode, p.show_last_seen, p.show_read_receipts, p.chat_lock_enabled
             FROM users u
             INNER JOIN user_profiles p ON p.user_id = u.id
             WHERE u.id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch();

        if (!$user || $user['status'] !== 'active') {
            self::clearUserSession();
            self::reject($asJson, 'Account is unavailable or suspended.');
        }

        $user['session_id'] = (int) $session['session_id'];
        $user['device_id'] = (int) $session['device_id'];
        return $user;
    }

    public static function currentUserOrNull(): ?array
    {
        start_secure_session();
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $sessionToken = (string) ($_SESSION['session_token'] ?? '');
        if ($userId <= 0 || $sessionToken === '') {
            return null;
        }
        try {
            $pdo = Database::getConnection();
            $session = DeviceService::validateActiveSession($pdo, $userId, $sessionToken);
            if ($session === null) {
                self::clearUserSession();
                return null;
            }
            $stmt = $pdo->prepare(
                'SELECT u.id, u.user_code, u.email, u.display_name, u.status,
                        p.avatar_path, p.google_avatar_url, p.bio, p.status_message,
                        p.theme_mode, p.show_last_seen, p.show_read_receipts, p.chat_lock_enabled
                 FROM users u
                 INNER JOIN user_profiles p ON p.user_id = u.id
                 WHERE u.id = :id LIMIT 1'
            );
            $stmt->execute(['id' => $userId]);
            $user = $stmt->fetch();
            if (!$user || $user['status'] !== 'active') {
                self::clearUserSession();
                return null;
            }
            $user['session_id'] = (int) $session['session_id'];
            $user['device_id'] = (int) $session['device_id'];
            return $user;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function clearUserSession(): void
    {
        unset(
            $_SESSION['user_id'],
            $_SESSION['session_id'],
            $_SESSION['device_id'],
            $_SESSION['session_token'],
            $_SESSION['chat_lock_unlocked_until'],
            $_SESSION['last_activity_touch']
        );
    }

    private static function reject(bool $asJson, string $message): never
    {
        if ($asJson) {
            json_response(['ok' => false, 'error' => $message, 'code' => 'UNAUTHORIZED'], 401);
        }
        header('Location: ' . app_url('public/login.php'));
        exit;
    }
}
