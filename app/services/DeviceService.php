<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Tracks client devices, parses User-Agent info, manages active sessions, and enforces device bans.
 */
final class DeviceService
{
    public static function parseUserAgent(string $ua): array
    {
        $deviceType = 'desktop';
        $os = 'Unknown OS';
        $browser = 'Unknown Browser';

        if (preg_match('/iPad|Tablet|PlayBook|Silk|(android(?!.*mobile))/i', $ua)) {
            $deviceType = 'tablet';
        } elseif (preg_match('/Mobile|iPhone|iPod|Android.*Mobile|Windows Phone|BlackBerry/i', $ua)) {
            $deviceType = 'mobile';
        } elseif ($ua === '') {
            $deviceType = 'unknown';
        }

        if (preg_match('/Windows NT 10\.0/i', $ua)) {
            $os = 'Windows 10/11';
        } elseif (preg_match('/Windows NT 6\.3/i', $ua)) {
            $os = 'Windows 8.1';
        } elseif (preg_match('/Windows/i', $ua)) {
            $os = 'Windows';
        } elseif (preg_match('/iPhone OS ([0-9_]+)/i', $ua, $m)) {
            $os = 'iOS ' . str_replace('_', '.', $m[1]);
        } elseif (preg_match('/iPad.*OS ([0-9_]+)/i', $ua, $m)) {
            $os = 'iPadOS ' . str_replace('_', '.', $m[1]);
        } elseif (preg_match('/Mac OS X ([0-9_]+)/i', $ua, $m)) {
            $os = 'macOS ' . str_replace('_', '.', $m[1]);
        } elseif (preg_match('/Android ([0-9\.]+)/i', $ua, $m)) {
            $os = 'Android ' . $m[1];
        } elseif (preg_match('/CrOS/i', $ua)) {
            $os = 'ChromeOS';
        } elseif (preg_match('/Linux/i', $ua)) {
            $os = 'Linux';
        }

        if (preg_match('/Edg\/([0-9\.]+)/i', $ua, $m)) {
            $browser = 'Microsoft Edge ' . $m[1];
        } elseif (preg_match('/OPR\/([0-9\.]+)/i', $ua, $m)) {
            $browser = 'Opera ' . $m[1];
        } elseif (preg_match('/Chrome\/([0-9\.]+)/i', $ua, $m) && !preg_match('/Edg|OPR/i', $ua)) {
            $browser = 'Chrome ' . $m[1];
        } elseif (preg_match('/Firefox\/([0-9\.]+)/i', $ua, $m)) {
            $browser = 'Firefox ' . $m[1];
        } elseif (preg_match('/Version\/([0-9\.]+).*Safari/i', $ua, $m)) {
            $browser = 'Safari ' . $m[1];
        } elseif (preg_match('/Safari/i', $ua)) {
            $browser = 'Safari';
        }

        $shortBrowser = explode(' ', $browser)[0] ?? 'Browser';
        $shortOs = explode(' ', $os)[0] ?? 'Device';
        $deviceName = trim("{$shortBrowser} on {$shortOs}");

        return [
            'device_name' => mb_substr($deviceName, 0, 150),
            'device_type' => $deviceType,
            'browser' => mb_substr($browser, 0, 100),
            'os' => mb_substr($os, 0, 100),
            'user_agent' => mb_substr($ua, 0, 500),
        ];
    }

    public static function getOrCreateClientFingerprint(): string
    {
        $cookieName = 'DEE_DEVICE_FP';
        $existing = $_COOKIE[$cookieName] ?? '';
        if (is_string($existing) && preg_match('/^[a-f0-9]{64}$/', $existing)) {
            return $existing;
        }

        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $lang = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '';
        $fp = hash('sha256', random_bytes(24) . '|' . $ua . '|' . $lang);

        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie($cookieName, $fp, [
                'expires' => time() + (365 * 86400 * 2),
                'path' => '/',
                'secure' => is_https() || (bool) app_config('session.secure', false),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        $_COOKIE[$cookieName] = $fp;
        return $fp;
    }

    public static function isFingerprintBanned(PDO $pdo, string $fingerprint): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM devices WHERE device_fingerprint = :fp AND is_banned = 1 LIMIT 1');
        $stmt->execute(['fp' => $fingerprint]);
        return $stmt->fetchColumn() !== false;
    }

    public static function registerDeviceAndCreateSession(PDO $pdo, int $userId): array
    {
        $fingerprint = self::getOrCreateClientFingerprint();
        if (self::isFingerprintBanned($pdo, $fingerprint)) {
            throw new RuntimeException('This device has been banned from accessing DEE MESSAGING.');
        }

        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $parsed = self::parseUserAgent($ua);
        $ip = get_client_ip();

        $find = $pdo->prepare('SELECT id, is_banned, ban_reason FROM devices WHERE user_id = :uid AND device_fingerprint = :fp LIMIT 1');
        $find->execute(['uid' => $userId, 'fp' => $fingerprint]);
        $device = $find->fetch();

        if ($device) {
            if ((int) $device['is_banned'] === 1) {
                throw new RuntimeException('This device is banned: ' . ($device['ban_reason'] ?: 'Policy violation.'));
            }
            $deviceId = (int) $device['id'];
            $upd = $pdo->prepare(
                'UPDATE devices
                 SET device_name = :dname, device_type = :dtype, browser = :browser, os = :os,
                     ip_address = :ip, user_agent = :ua, last_active_at = NOW()
                 WHERE id = :id'
            );
            $upd->execute([
                'dname' => $parsed['device_name'],
                'dtype' => $parsed['device_type'],
                'browser' => $parsed['browser'],
                'os' => $parsed['os'],
                'ip' => $ip,
                'ua' => $parsed['user_agent'],
                'id' => $deviceId,
            ]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO devices (user_id, device_fingerprint, device_name, device_type, browser, os, ip_address, user_agent, last_active_at)
                 VALUES (:uid, :fp, :dname, :dtype, :browser, :os, :ip, :ua, NOW())'
            );
            $ins->execute([
                'uid' => $userId,
                'fp' => $fingerprint,
                'dname' => $parsed['device_name'],
                'dtype' => $parsed['device_type'],
                'browser' => $parsed['browser'],
                'os' => $parsed['os'],
                'ip' => $ip,
                'ua' => $parsed['user_agent'],
            ]);
            $deviceId = (int) $pdo->lastInsertId();
        }

        $rawSessionToken = SecurityService::generateToken(32);
        $rawWsToken = SecurityService::generateToken(32);
        $lifetime = (int) app_config('session.lifetime', 604800);
        $expiresAt = date('Y-m-d H:i:s', time() + $lifetime);

        $insSess = $pdo->prepare(
            'INSERT INTO user_sessions (user_id, device_id, session_token_hash, ws_token_hash, php_session_id, ip_address, expires_at, last_activity_at)
             VALUES (:uid, :did, :sth, :wth, :psid, :ip, :exp, NOW())'
        );
        $insSess->execute([
            'uid' => $userId,
            'did' => $deviceId,
            'sth' => SecurityService::hashToken($rawSessionToken),
            'wth' => SecurityService::hashToken($rawWsToken),
            'psid' => session_id() ?: null,
            'ip' => $ip,
            'exp' => $expiresAt,
        ]);

        $sessionId = (int) $pdo->lastInsertId();

        // Capture approximate IP-based country/network info once on sign-in (non-blocking)
        IpInfoService::recordLoginLocation($pdo, $userId, $deviceId, $sessionId, $ip);

        return [
            'session_id' => $sessionId,
            'device_id' => $deviceId,
            'session_token' => $rawSessionToken,
            'ws_token' => $rawWsToken,
        ];
    }

    public static function validateActiveSession(PDO $pdo, int $userId, string $rawSessionToken): ?array
    {
        $hash = SecurityService::hashToken($rawSessionToken);
        $stmt = $pdo->prepare(
            'SELECT s.id AS session_id, s.device_id, s.is_revoked, s.expires_at,
                    d.is_banned AS device_banned, d.device_fingerprint,
                    u.status AS user_status
             FROM user_sessions s
             INNER JOIN devices d ON d.id = s.device_id
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.user_id = :uid AND s.session_token_hash = :hash
             LIMIT 1'
        );
        $stmt->execute(['uid' => $userId, 'hash' => $hash]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }
        if ((int) $row['is_revoked'] === 1 || (int) $row['device_banned'] === 1) {
            return null;
        }
        if ($row['user_status'] !== 'active') {
            return null;
        }
        if (strtotime((string) $row['expires_at']) < time()) {
            return null;
        }
        if (self::isFingerprintBanned($pdo, (string) $row['device_fingerprint'])) {
            return null;
        }

        // Throttled activity update (every 60s)
        $lastTouch = (int) ($_SESSION['last_activity_touch'] ?? 0);
        if (time() - $lastTouch >= 60) {
            $currentIp = get_client_ip();
            $pdo->prepare('UPDATE user_sessions SET last_activity_at = NOW(), ip_address = :ip WHERE id = :id')
                ->execute(['ip' => $currentIp, 'id' => $row['session_id']]);
            $pdo->prepare('UPDATE devices SET last_active_at = NOW(), ip_address = :ip WHERE id = :did')
                ->execute(['ip' => $currentIp, 'did' => $row['device_id']]);
            IpInfoService::touchSessionLastSeen($pdo, (int) $row['session_id']);
            $_SESSION['last_activity_touch'] = time();
        }

        return $row;
    }

    public static function issueFreshWsToken(PDO $pdo, int $sessionId): string
    {
        $rawWsToken = SecurityService::generateToken(32);
        $pdo->prepare('UPDATE user_sessions SET ws_token_hash = :wth WHERE id = :id')
            ->execute(['wth' => SecurityService::hashToken($rawWsToken), 'id' => $sessionId]);
        return $rawWsToken;
    }

    public static function revokeSession(PDO $pdo, int $sessionId): void
    {
        $pdo->prepare('UPDATE user_sessions SET is_revoked = 1, revoked_at = NOW(), ws_token_hash = NULL WHERE id = :id')
            ->execute(['id' => $sessionId]);
    }
}
