<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\User;
use App\Services\DeviceService;
use App\Services\GoogleAuthService;
use App\Services\SecurityService;
use App\Services\WebSocketBridge;
use RuntimeException;

final class AuthController
{
    public static function completeGoogleSignIn(array $googleProfile): array
    {
        $pdo = Database::getConnection();
        $user = User::findOrCreateFromGoogle($pdo, $googleProfile);

        // Register device and create DB-tracked session (checks device ban too)
        session_regenerate_id(true);
        $sessionInfo = DeviceService::registerDeviceAndCreateSession($pdo, (int) $user['id']);

        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['session_id'] = (int) $sessionInfo['session_id'];
        $_SESSION['device_id'] = (int) $sessionInfo['device_id'];
        $_SESSION['session_token'] = $sessionInfo['session_token'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['last_activity_touch'] = time();

        return [
            'user' => User::toPublicArray($user, true),
            'session_id' => $sessionInfo['session_id'],
        ];
    }

    public static function handleGisVerify(): void
    {
        $body = read_json_body();
        $credential = trim((string) ($body['credential'] ?? $_POST['credential'] ?? ''));
        if ($credential === '') {
            json_response(['ok' => false, 'error' => 'Missing Google identity credential.'], 400);
        }

        try {
            $googleProfile = GoogleAuthService::verifyIdToken($credential);
            $result = self::completeGoogleSignIn($googleProfile);
            json_response([
                'ok' => true,
                'user' => $result['user'],
                'redirect' => app_url('index.php'),
            ]);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 401);
        }
    }

    public static function logoutCurrentSession(): void
    {
        start_secure_session();
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $sessionId = (int) ($_SESSION['session_id'] ?? 0);

        if ($userId > 0 && $sessionId > 0) {
            try {
                $pdo = Database::getConnection();
                DeviceService::revokeSession($pdo, $sessionId);
                WebSocketBridge::forceDisconnect($userId, $sessionId, 'Logged out');
            } catch (\Throwable) {
                // Continue clearing session
            }
        }

        AuthMiddleware::clearUserSession();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function getWsToken(array $user): void
    {
        $pdo = Database::getConnection();
        $wsToken = DeviceService::issueFreshWsToken($pdo, (int) $user['session_id']);
        json_response([
            'ok' => true,
            'ws_token' => $wsToken,
            'ws_url' => (string) app_config('websocket.public_url', 'ws://localhost:8080'),
            'user_id' => (int) $user['id'],
        ]);
    }

    public static function listMySessions(array $user): void
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT s.id, s.device_id, s.ip_address, s.last_activity_at, s.created_at,
                    d.device_name, d.device_type, d.browser, d.os
             FROM user_sessions s
             INNER JOIN devices d ON d.id = s.device_id
             WHERE s.user_id = :uid AND s.is_revoked = 0 AND s.expires_at > NOW()
             ORDER BY s.last_activity_at DESC'
        );
        $stmt->execute(['uid' => $user['id']]);
        $rows = $stmt->fetchAll() ?: [];
        foreach ($rows as &$r) {
            $r['is_current'] = ((int) $r['id'] === (int) $user['session_id']);
        }
        json_response(['ok' => true, 'sessions' => $rows]);
    }

    public static function revokeMySession(array $user): void
    {
        $body = read_json_body();
        $targetSessionId = (int) ($body['session_id'] ?? 0);
        if ($targetSessionId <= 0) {
            json_response(['ok' => false, 'error' => 'Invalid session ID.'], 400);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id FROM user_sessions WHERE id = :sid AND user_id = :uid LIMIT 1');
        $stmt->execute(['sid' => $targetSessionId, 'uid' => $user['id']]);
        if (!$stmt->fetch()) {
            json_response(['ok' => false, 'error' => 'Session not found.'], 404);
        }

        DeviceService::revokeSession($pdo, $targetSessionId);
        WebSocketBridge::forceDisconnect((int) $user['id'], $targetSessionId, 'Session revoked by user');

        json_response(['ok' => true, 'revoked_session_id' => $targetSessionId]);
    }
}
