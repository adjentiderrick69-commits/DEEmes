<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\Admin;
use App\Models\Badge;
use App\Models\User;
use App\Services\DeviceService;
use App\Services\IpInfoService;
use App\Services\MessageCleanupService;
use App\Services\SecurityService;
use App\Services\WebSocketBridge;
use PDO;

final class AdminController
{
    public static function stats(array $admin): void
    {
        $pdo = Database::getConnection();
        json_response([
            'ok' => true,
            'admin' => $admin,
            'stats' => Admin::getDashboardStats($pdo),
        ]);
    }

    public static function listUsers(array $admin): void
    {
        $pdo = Database::getConnection();
        $q = trim((string) ($_GET['q'] ?? ''));
        $filter = (string) ($_GET['filter'] ?? 'all');
        $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));

        $where = ['1=1'];
        $params = [];

        if ($q !== '') {
            $where[] = '(BINARY u.user_code = :exactCode OR u.display_name LIKE :likeQ OR u.email LIKE :likeQ2)';
            $params['exactCode'] = $q;
            $params['likeQ'] = '%' . $q . '%';
            $params['likeQ2'] = '%' . $q . '%';
        }

        if ($filter === 'active') {
            $where[] = 'u.status = "active" AND u.last_seen_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)';
        } elseif ($filter === 'inactive') {
            $where[] = 'u.status = "active" AND (u.last_seen_at IS NULL OR u.last_seen_at < DATE_SUB(NOW(), INTERVAL 7 DAY))';
        } elseif ($filter === 'online') {
            $where[] = 'u.is_online = 1';
        } elseif ($filter === 'suspended') {
            $where[] = 'u.status IN ("suspended", "banned")';
        } elseif ($filter === 'reported') {
            $where[] = 'EXISTS (SELECT 1 FROM message_reports mr WHERE mr.reported_user_id = u.id)';
        }

        $whereSql = implode(' AND ', $where);
        $sql = "
            SELECT u.id, u.user_code, u.email, u.display_name, u.status, u.suspension_reason,
                   u.suspended_until, u.is_online, u.last_seen_at, u.created_at,
                   p.avatar_path, p.google_avatar_url, p.bio,
                   (SELECT COUNT(*) FROM message_reports mr WHERE mr.reported_user_id = u.id) AS report_count,
                   (SELECT COUNT(*) FROM user_sessions us WHERE us.user_id = u.id AND us.is_revoked = 0 AND us.expires_at > NOW()) AS active_sessions
            FROM users u
            INNER JOIN user_profiles p ON p.user_id = u.id
            WHERE {$whereSql}
            ORDER BY u.created_at DESC
            LIMIT {$limit} OFFSET {$offset}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        $ids = array_column($rows, 'id');
        $badgesMap = Badge::getForUsers($pdo, $ids);

        foreach ($rows as &$r) {
            $uid = (int) $r['id'];
            $r['id'] = $uid;
            $r['is_online'] = (bool) $r['is_online'];
            $r['report_count'] = (int) $r['report_count'];
            $r['active_sessions'] = (int) $r['active_sessions'];
            $r['avatar_url'] = User::resolveAvatarUrl($r);
            $r['badges'] = $badgesMap[$uid] ?? [];
        }

        json_response(['ok' => true, 'users' => $rows]);
    }

    public static function updateUserStatus(array $admin): void
    {
        $body = read_json_body();
        $targetUserId = (int) ($body['user_id'] ?? 0);
        $status = (string) ($body['status'] ?? '');
        $reason = SecurityService::sanitizePlainText((string) ($body['reason'] ?? ''), 500);
        $hours = isset($body['duration_hours']) && is_numeric($body['duration_hours']) ? (int) $body['duration_hours'] : null;

        if ($targetUserId <= 0 || !in_array($status, ['active', 'suspended', 'banned'], true)) {
            json_response(['ok' => false, 'error' => 'Invalid user ID or status.'], 422);
        }

        $pdo = Database::getConnection();
        $suspendedUntil = ($status === 'suspended' && $hours !== null && $hours > 0)
            ? date('Y-m-d H:i:s', time() + ($hours * 3600))
            : null;

        $pdo->prepare(
            'UPDATE users
             SET status = :st, suspension_reason = :reason, suspended_until = :until,
                 is_online = IF(:st2 != "active", 0, is_online)
             WHERE id = :id'
        )->execute([
            'st' => $status,
            'st2' => $status,
            'reason' => $status === 'active' ? null : ($reason ?: 'Policy violation'),
            'until' => $suspendedUntil,
            'id' => $targetUserId,
        ]);

        if ($status !== 'active') {
            $pdo->prepare('UPDATE user_sessions SET is_revoked = 1, revoked_at = NOW(), ws_token_hash = NULL WHERE user_id = :uid AND is_revoked = 0')
                ->execute(['uid' => $targetUserId]);
            WebSocketBridge::forceDisconnect($targetUserId, null, "Account {$status}");
        }

        Admin::logAction(
            $pdo,
            (int) $admin['id'],
            'user_status_' . $status,
            'user',
            (string) $targetUserId,
            "Changed user #{$targetUserId} status to {$status}" . ($reason ? " ({$reason})" : ''),
            ['status' => $status, 'reason' => $reason, 'until' => $suspendedUntil]
        );

        json_response(['ok' => true, 'user_id' => $targetUserId, 'status' => $status]);
    }

    public static function listDevicesAndSessions(array $admin): void
    {
        $pdo = Database::getConnection();
        $q = trim((string) ($_GET['q'] ?? ''));

        $where = '1=1';
        $params = [];
        if ($q !== '') {
            $where = '(u.display_name LIKE :q1 OR BINARY u.user_code = :qCode OR d.device_name LIKE :q2 OR d.ip_address LIKE :q3)';
            $params = [
                'q1' => '%' . $q . '%',
                'qCode' => $q,
                'q2' => '%' . $q . '%',
                'q3' => '%' . $q . '%',
            ];
        }

        $devicesStmt = $pdo->prepare(
            "SELECT d.id, d.user_id, d.device_name, d.device_type, d.browser, d.os,
                    d.ip_address, d.country, d.country_code, d.continent, d.asn, d.as_name, d.location_updated_at,
                    d.is_banned, d.ban_reason, d.banned_at, d.last_active_at, d.created_at,
                    u.display_name, u.user_code, u.email,
                    (SELECT COUNT(*) FROM user_sessions us WHERE us.device_id = d.id AND us.is_revoked = 0 AND us.expires_at > NOW()) AS active_session_count
             FROM devices d
             INNER JOIN users u ON u.id = d.user_id
             WHERE {$where}
             ORDER BY d.last_active_at DESC
             LIMIT 100"
        );
        $devicesStmt->execute($params);
        $devices = $devicesStmt->fetchAll() ?: [];

        $sessionsStmt = $pdo->prepare(
            "SELECT s.id, s.user_id, s.device_id, s.ip_address, s.is_revoked, s.expires_at,
                    s.last_activity_at, s.created_at,
                    d.device_name, d.device_type, d.browser, d.os, d.is_banned AS device_banned,
                    COALESCE(dll.country, d.country) AS country,
                    COALESCE(dll.country_code, d.country_code) AS country_code,
                    COALESCE(dll.asn, d.asn) AS asn,
                    COALESCE(dll.as_name, d.as_name) AS as_name,
                    u.display_name, u.user_code,
                    (SELECT COUNT(*) FROM user_sessions us2 WHERE us2.user_id = s.user_id AND us2.is_revoked = 0 AND us2.expires_at > NOW()) AS user_active_sessions
             FROM user_sessions s
             INNER JOIN devices d ON d.id = s.device_id
             INNER JOIN users u ON u.id = s.user_id
             LEFT JOIN device_login_locations dll ON dll.session_id = s.id
             WHERE s.is_revoked = 0 AND s.expires_at > NOW() AND {$where}
             ORDER BY s.last_activity_at DESC
             LIMIT 100"
        );
        $sessionsStmt->execute($params);
        $sessions = $sessionsStmt->fetchAll() ?: [];

        json_response([
            'ok' => true,
            'devices' => $devices,
            'active_sessions' => $sessions,
        ]);
    }

    public static function listDeviceLocations(array $admin): void
    {
        $pdo = Database::getConnection();

        $q = trim((string) ($_GET['q'] ?? ''));
        $country = strtoupper(trim((string) ($_GET['country'] ?? '')));
        $dateFrom = trim((string) ($_GET['date_from'] ?? ''));
        $dateTo = trim((string) ($_GET['date_to'] ?? ''));
        $status = (string) ($_GET['status'] ?? 'all');
        $multiSessionOnly = ((string) ($_GET['multi_session'] ?? '')) === '1';
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = max(5, min(100, (int) ($_GET['per_page'] ?? 20)));
        $offset = ($page - 1) * $perPage;

        $where = ['1=1'];
        $params = [];

        if ($q !== '') {
            $where[] = '(u.display_name LIKE :q1 OR BINARY u.user_code = :qCode OR u.email LIKE :q2 OR dll.ip_address LIKE :q3 OR d.device_name LIKE :q4 OR dll.as_name LIKE :q5 OR dll.asn LIKE :q6)';
            $params['q1'] = '%' . $q . '%';
            $params['qCode'] = $q;
            $params['q2'] = '%' . $q . '%';
            $params['q3'] = '%' . $q . '%';
            $params['q4'] = '%' . $q . '%';
            $params['q5'] = '%' . $q . '%';
            $params['q6'] = '%' . $q . '%';
        }

        if ($country !== '' && $country !== 'ALL') {
            if ($country === '__PRIVATE__') {
                $where[] = 'dll.lookup_status = "private_ip"';
            } elseif ($country === '__UNKNOWN__') {
                $where[] = '(dll.country_code IS NULL OR dll.country_code = "") AND dll.lookup_status != "private_ip"';
            } elseif (preg_match('/^[A-Z]{2,8}$/', $country)) {
                $where[] = 'dll.country_code = :cc';
                $params['cc'] = $country;
            }
        }

        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = 'dll.login_at >= :dfrom';
            $params['dfrom'] = $dateFrom . ' 00:00:00';
        }
        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = 'dll.login_at <= :dto';
            $params['dto'] = $dateTo . ' 23:59:59';
        }

        if ($status === 'active') {
            $where[] = 's.id IS NOT NULL AND s.is_revoked = 0 AND s.expires_at > NOW() AND (d.id IS NULL OR d.is_banned = 0)';
        } elseif ($status === 'inactive') {
            $where[] = '(s.id IS NULL OR s.is_revoked = 1 OR s.expires_at <= NOW()) AND (d.id IS NULL OR d.is_banned = 0)';
        } elseif ($status === 'banned') {
            $where[] = 'd.is_banned = 1';
        }

        if ($multiSessionOnly) {
            $where[] = '(SELECT COUNT(*) FROM user_sessions ms WHERE ms.user_id = dll.user_id AND ms.is_revoked = 0 AND ms.expires_at > NOW()) > 1';
        }

        $whereSql = implode(' AND ', $where);
        $baseFrom = '
            FROM device_login_locations dll
            INNER JOIN users u ON u.id = dll.user_id
            LEFT JOIN devices d ON d.id = dll.device_id
            LEFT JOIN user_sessions s ON s.id = dll.session_id
        ';

        // 1. Total count for pagination
        $countStmt = $pdo->prepare("SELECT COUNT(*) {$baseFrom} WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
            $offset = ($page - 1) * $perPage;
        }

        // 2. Paginated records
        $dataSql = "
            SELECT
                dll.id,
                dll.user_id,
                dll.device_id,
                dll.session_id,
                dll.ip_address,
                dll.country,
                dll.country_code,
                dll.continent,
                dll.continent_code,
                dll.asn,
                dll.as_name,
                dll.as_domain,
                dll.lookup_status,
                dll.login_at,
                COALESCE(s.last_activity_at, dll.last_seen_at) AS last_seen_at,
                u.user_code,
                u.display_name,
                u.email,
                u.status AS user_status,
                u.is_online AS user_is_online,
                d.device_name,
                d.device_type,
                d.browser,
                d.os,
                COALESCE(d.is_banned, 0) AS device_banned,
                s.is_revoked AS session_revoked,
                s.expires_at AS session_expires_at,
                (s.id IS NOT NULL AND s.is_revoked = 0 AND s.expires_at > NOW()) AS is_session_active,
                (SELECT COUNT(*) FROM user_sessions us WHERE us.user_id = dll.user_id AND us.is_revoked = 0 AND us.expires_at > NOW()) AS active_session_count
            {$baseFrom}
            WHERE {$whereSql}
            ORDER BY dll.login_at DESC, dll.id DESC
            LIMIT {$perPage} OFFSET {$offset}
        ";
        $dataStmt = $pdo->prepare($dataSql);
        $dataStmt->execute($params);
        $records = $dataStmt->fetchAll() ?: [];

        foreach ($records as &$rec) {
            $isActive = ((int) $rec['is_session_active']) === 1;
            $isBanned = ((int) $rec['device_banned']) === 1;
            $isRevoked = $rec['session_revoked'] !== null && ((int) $rec['session_revoked']) === 1;
            $activeCount = (int) $rec['active_session_count'];

            $rec['id'] = (int) $rec['id'];
            $rec['user_id'] = (int) $rec['user_id'];
            $rec['device_id'] = $rec['device_id'] !== null ? (int) $rec['device_id'] : null;
            $rec['session_id'] = $rec['session_id'] !== null ? (int) $rec['session_id'] : null;
            $rec['device_banned'] = $isBanned;
            $rec['is_session_active'] = $isActive;
            $rec['active_session_count'] = $activeCount;
            $rec['is_multi_session'] = $activeCount > 1;
            $rec['session_status'] = $isBanned
                ? 'banned'
                : ($isActive ? 'active' : ($isRevoked ? 'revoked' : 'inactive'));
        }
        unset($rec);

        // 3. Country-level activity summary (strictly aggregated by country_code)
        $countryStmt = $pdo->prepare("
            SELECT
                dll.country_code,
                COALESCE(MAX(dll.country), dll.country_code) AS country,
                MAX(dll.continent) AS continent,
                COUNT(DISTINCT dll.user_id) AS user_count,
                COUNT(DISTINCT dll.device_id) AS device_count,
                COUNT(*) AS login_count,
                COUNT(DISTINCT CASE WHEN s.id IS NOT NULL AND s.is_revoked = 0 AND s.expires_at > NOW() THEN s.id END) AS active_session_count
            {$baseFrom}
            WHERE {$whereSql} AND dll.country_code IS NOT NULL AND dll.country_code != ''
            GROUP BY dll.country_code
            ORDER BY user_count DESC, device_count DESC, login_count DESC
            LIMIT 120
        ");
        $countryStmt->execute($params);
        $countriesSummary = array_map(static fn (array $r): array => [
            'country_code' => (string) $r['country_code'],
            'country' => (string) $r['country'],
            'continent' => $r['continent'] !== null ? (string) $r['continent'] : null,
            'user_count' => (int) $r['user_count'],
            'device_count' => (int) $r['device_count'],
            'login_count' => (int) $r['login_count'],
            'active_session_count' => (int) $r['active_session_count'],
        ], $countryStmt->fetchAll() ?: []);

        // 4. All distinct countries for dropdown filter
        $availRows = $pdo->query(
            'SELECT country_code, COALESCE(MAX(country), country_code) AS country
             FROM device_login_locations
             WHERE country_code IS NOT NULL AND country_code != ""
             GROUP BY country_code
             ORDER BY country ASC'
        )->fetchAll() ?: [];

        // 5. High-level overview metrics
        $overviewTotal = (int) $pdo->query('SELECT COUNT(*) FROM device_login_locations')->fetchColumn();
        $overviewActiveSessions = (int) $pdo->query('SELECT COUNT(*) FROM user_sessions WHERE is_revoked = 0 AND expires_at > NOW()')->fetchColumn();
        $overviewMultiSession = (int) $pdo->query(
            'SELECT COUNT(*) FROM (
                SELECT user_id FROM user_sessions WHERE is_revoked = 0 AND expires_at > NOW() GROUP BY user_id HAVING COUNT(*) > 1
             ) t'
        )->fetchColumn();
        $overviewCountries = (int) $pdo->query('SELECT COUNT(DISTINCT country_code) FROM device_login_locations WHERE country_code IS NOT NULL AND country_code != ""')->fetchColumn();

        json_response([
            'ok' => true,
            'records' => $records,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
            'countries_summary' => $countriesSummary,
            'available_countries' => $availRows,
            'overview' => [
                'total_records' => $overviewTotal,
                'active_sessions' => $overviewActiveSessions,
                'multi_session_accounts' => $overviewMultiSession,
                'distinct_countries' => $overviewCountries,
                'ipinfo_configured' => IpInfoService::isConfigured(),
            ],
        ]);
    }

    public static function userLocationHistory(array $admin): void
    {
        $userId = (int) ($_GET['user_id'] ?? 0);
        if ($userId <= 0) {
            json_response(['ok' => false, 'error' => 'Invalid user ID.'], 422);
        }

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = max(5, min(100, (int) ($_GET['per_page'] ?? 25)));
        $offset = ($page - 1) * $perPage;

        $pdo = Database::getConnection();
        $target = User::findById($pdo, $userId);
        if (!$target) {
            json_response(['ok' => false, 'error' => 'User not found.'], 404);
        }

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM device_login_locations WHERE user_id = :uid');
        $countStmt->execute(['uid' => $userId]);
        $total = (int) $countStmt->fetchColumn();
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
            $offset = ($page - 1) * $perPage;
        }

        $histStmt = $pdo->prepare(
            "SELECT
                dll.id, dll.device_id, dll.session_id, dll.ip_address,
                dll.country, dll.country_code, dll.continent, dll.continent_code,
                dll.asn, dll.as_name, dll.as_domain, dll.lookup_status,
                dll.login_at, COALESCE(s.last_activity_at, dll.last_seen_at) AS last_seen_at,
                d.device_name, d.device_type, d.browser, d.os, COALESCE(d.is_banned, 0) AS device_banned,
                s.is_revoked AS session_revoked,
                (s.id IS NOT NULL AND s.is_revoked = 0 AND s.expires_at > NOW()) AS is_session_active
             FROM device_login_locations dll
             LEFT JOIN devices d ON d.id = dll.device_id
             LEFT JOIN user_sessions s ON s.id = dll.session_id
             WHERE dll.user_id = :uid
             ORDER BY dll.login_at DESC, dll.id DESC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        $histStmt->execute(['uid' => $userId]);
        $history = $histStmt->fetchAll() ?: [];

        foreach ($history as &$h) {
            $isActive = ((int) $h['is_session_active']) === 1;
            $isBanned = ((int) $h['device_banned']) === 1;
            $isRevoked = $h['session_revoked'] !== null && ((int) $h['session_revoked']) === 1;
            $h['device_banned'] = $isBanned;
            $h['is_session_active'] = $isActive;
            $h['session_status'] = $isBanned ? 'banned' : ($isActive ? 'active' : ($isRevoked ? 'revoked' : 'inactive'));
        }
        unset($h);

        $sessStmt = $pdo->prepare(
            'SELECT s.id, s.device_id, s.ip_address, s.created_at, s.last_activity_at, s.expires_at,
                    d.device_name, d.device_type, d.browser, d.os,
                    COALESCE(dll.country, d.country) AS country,
                    COALESCE(dll.country_code, d.country_code) AS country_code,
                    COALESCE(dll.asn, d.asn) AS asn,
                    COALESCE(dll.as_name, d.as_name) AS as_name
             FROM user_sessions s
             INNER JOIN devices d ON d.id = s.device_id
             LEFT JOIN device_login_locations dll ON dll.session_id = s.id
             WHERE s.user_id = :uid AND s.is_revoked = 0 AND s.expires_at > NOW()
             ORDER BY s.last_activity_at DESC'
        );
        $sessStmt->execute(['uid' => $userId]);
        $activeSessions = $sessStmt->fetchAll() ?: [];

        json_response([
            'ok' => true,
            'user' => [
                'id' => (int) $target['id'],
                'user_code' => $target['user_code'],
                'display_name' => $target['display_name'],
                'email' => $target['email'],
                'status' => $target['status'],
                'is_online' => (bool) $target['is_online'],
            ],
            'active_sessions' => $activeSessions,
            'active_session_count' => count($activeSessions),
            'is_multi_session' => count($activeSessions) > 1,
            'history' => $history,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ]);
    }

    public static function revokeSession(array $admin): void
    {
        $body = read_json_body();
        $sessionId = (int) ($body['session_id'] ?? 0);
        if ($sessionId <= 0) {
            json_response(['ok' => false, 'error' => 'Invalid session ID.'], 422);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT user_id FROM user_sessions WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $sessionId]);
        $userId = (int) ($stmt->fetchColumn() ?: 0);
        if ($userId <= 0) {
            json_response(['ok' => false, 'error' => 'Session not found.'], 404);
        }

        DeviceService::revokeSession($pdo, $sessionId);
        WebSocketBridge::forceDisconnect($userId, $sessionId, 'Session revoked by administrator');

        Admin::logAction($pdo, (int) $admin['id'], 'revoke_session', 'session', (string) $sessionId, "Revoked session #{$sessionId} for user #{$userId}");
        json_response(['ok' => true, 'session_id' => $sessionId]);
    }

    public static function setDeviceBan(array $admin): void
    {
        $body = read_json_body();
        $deviceId = (int) ($body['device_id'] ?? 0);
        $ban = (bool) ($body['ban'] ?? true);
        $reason = SecurityService::sanitizePlainText((string) ($body['reason'] ?? ''), 500);

        if ($deviceId <= 0) {
            json_response(['ok' => false, 'error' => 'Invalid device ID.'], 422);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id, user_id, device_fingerprint, device_name FROM devices WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $deviceId]);
        $device = $stmt->fetch();
        if (!$device) {
            json_response(['ok' => false, 'error' => 'Device not found.'], 404);
        }

        if ($ban) {
            $pdo->prepare('UPDATE devices SET is_banned = 1, ban_reason = :r, banned_at = NOW() WHERE id = :id')
                ->execute(['r' => $reason ?: 'Banned by administrator', 'id' => $deviceId]);
            $pdo->prepare('UPDATE user_sessions SET is_revoked = 1, revoked_at = NOW(), ws_token_hash = NULL WHERE device_id = :did AND is_revoked = 0')
                ->execute(['did' => $deviceId]);
            WebSocketBridge::forceDisconnect((int) $device['user_id'], null, 'Device banned by administrator');
        } else {
            $pdo->prepare('UPDATE devices SET is_banned = 0, ban_reason = NULL, banned_at = NULL WHERE id = :id')
                ->execute(['id' => $deviceId]);
        }

        Admin::logAction(
            $pdo,
            (int) $admin['id'],
            $ban ? 'ban_device' : 'unban_device',
            'device',
            (string) $deviceId,
            ($ban ? 'Banned' : 'Unbanned') . " device #{$deviceId} ({$device['device_name']})" . ($reason ? ": {$reason}" : '')
        );

        json_response(['ok' => true, 'device_id' => $deviceId, 'is_banned' => $ban]);
    }

    public static function listBadges(array $admin): void
    {
        $pdo = Database::getConnection();
        json_response(['ok' => true, 'badges' => Badge::listAll($pdo)]);
    }

    public static function createBadge(array $admin): void
    {
        $body = read_json_body();
        $name = SecurityService::sanitizePlainText((string) ($body['name'] ?? ''), 80);
        $tagLabel = SecurityService::sanitizePlainText((string) ($body['tag_label'] ?? ''), 40);
        $colorHex = trim((string) ($body['color_hex'] ?? '#0A84FF'));
        $iconName = SecurityService::sanitizePlainText((string) ($body['icon_name'] ?? 'badge-check'), 40);
        $description = SecurityService::sanitizePlainText((string) ($body['description'] ?? ''), 255);

        if ($name === '' || $tagLabel === '') {
            json_response(['ok' => false, 'error' => 'Badge name and tag label are required.'], 422);
        }
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $colorHex)) {
            $colorHex = '#0A84FF';
        }
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $tagLabel) ?? '', '-'));
        if ($slug === '') {
            $slug = 'badge-' . bin2hex(random_bytes(3));
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO verification_badges (slug, name, tag_label, color_hex, icon_name, description)
             VALUES (:slug, :name, :tag, :color, :icon, :desc)'
        );
        try {
            $stmt->execute([
                'slug' => $slug,
                'name' => $name,
                'tag' => $tagLabel,
                'color' => $colorHex,
                'icon' => $iconName,
                'desc' => $description,
            ]);
        } catch (\Throwable) {
            json_response(['ok' => false, 'error' => 'A badge with a similar tag already exists.'], 409);
        }

        $badgeId = (int) $pdo->lastInsertId();
        Admin::logAction($pdo, (int) $admin['id'], 'create_badge', 'badge', (string) $badgeId, "Created verification badge '{$name}' ({$tagLabel})");

        json_response(['ok' => true, 'badge_id' => $badgeId, 'badges' => Badge::listAll($pdo)], 201);
    }

    public static function assignBadge(array $admin): void
    {
        $body = read_json_body();
        $userId = (int) ($body['user_id'] ?? 0);
        $badgeId = (int) ($body['badge_id'] ?? 0);
        $action = (string) ($body['action'] ?? 'assign'); // assign | remove
        $note = SecurityService::sanitizePlainText((string) ($body['note'] ?? ''), 255);

        if ($userId <= 0 || $badgeId <= 0 || !in_array($action, ['assign', 'remove'], true)) {
            json_response(['ok' => false, 'error' => 'Invalid badge assignment parameters.'], 422);
        }

        $pdo = Database::getConnection();
        if ($action === 'assign') {
            $pdo->prepare(
                'INSERT INTO user_badges (user_id, badge_id, assigned_by, note)
                 VALUES (:uid, :bid, :aid, :note)
                 ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by), note = VALUES(note)'
            )->execute(['uid' => $userId, 'bid' => $badgeId, 'aid' => $admin['id'], 'note' => $note ?: null]);
        } else {
            $pdo->prepare('DELETE FROM user_badges WHERE user_id = :uid AND badge_id = :bid')
                ->execute(['uid' => $userId, 'bid' => $badgeId]);
        }

        $updatedBadges = Badge::getForUser($pdo, $userId);
        Admin::logAction(
            $pdo,
            (int) $admin['id'],
            $action === 'assign' ? 'assign_badge' : 'remove_badge',
            'user',
            (string) $userId,
            ($action === 'assign' ? 'Assigned' : 'Removed') . " badge #{$badgeId} for user #{$userId}"
        );

        // Notify user in real time
        WebSocketBridge::publish([$userId], [
            'type' => 'badges_updated',
            'user_id' => $userId,
            'badges' => $updatedBadges,
        ]);

        json_response(['ok' => true, 'user_id' => $userId, 'badges' => $updatedBadges]);
    }

    public static function listReports(array $admin): void
    {
        $pdo = Database::getConnection();
        $status = (string) ($_GET['status'] ?? 'all');

        $where = '1=1';
        $params = [];
        if (in_array($status, ['pending', 'reviewed', 'action_taken', 'dismissed'], true)) {
            $where = 'r.status = :st';
            $params['st'] = $status;
        }

        $stmt = $pdo->prepare(
            "SELECT r.id, r.reporter_id, r.reported_user_id, r.message_id, r.conversation_id,
                    r.reason, r.details, r.status, r.admin_notes, r.reviewed_at, r.created_at,
                    rep.display_name AS reporter_name, rep.user_code AS reporter_code,
                    tgt.display_name AS reported_name, tgt.user_code AS reported_code, tgt.status AS reported_status,
                    m.body AS message_body, m.message_type AS message_type,
                    au.username AS reviewed_by_username
             FROM message_reports r
             INNER JOIN users rep ON rep.id = r.reporter_id
             INNER JOIN users tgt ON tgt.id = r.reported_user_id
             LEFT JOIN messages m ON m.id = r.message_id
             LEFT JOIN admin_users au ON au.id = r.reviewed_by
             WHERE {$where}
             ORDER BY FIELD(r.status, 'pending', 'reviewed', 'action_taken', 'dismissed'), r.created_at DESC
             LIMIT 100"
        );
        $stmt->execute($params);
        json_response(['ok' => true, 'reports' => $stmt->fetchAll() ?: []]);
    }

    public static function resolveReport(array $admin): void
    {
        $body = read_json_body();
        $reportId = (int) ($body['report_id'] ?? 0);
        $status = (string) ($body['status'] ?? 'reviewed');
        $notes = SecurityService::sanitizePlainText((string) ($body['admin_notes'] ?? ''), 1000);
        $moderateAction = (string) ($body['moderate_action'] ?? 'none'); // none | suspend | ban

        if ($reportId <= 0 || !in_array($status, ['reviewed', 'action_taken', 'dismissed'], true)) {
            json_response(['ok' => false, 'error' => 'Invalid report moderation request.'], 422);
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id, reported_user_id FROM message_reports WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $reportId]);
        $report = $stmt->fetch();
        if (!$report) {
            json_response(['ok' => false, 'error' => 'Report not found.'], 404);
        }

        $pdo->prepare(
            'UPDATE message_reports SET status = :st, admin_notes = :notes, reviewed_by = :aid, reviewed_at = NOW() WHERE id = :id'
        )->execute([
            'st' => $status,
            'notes' => $notes ?: null,
            'aid' => $admin['id'],
            'id' => $reportId,
        ]);

        if (in_array($moderateAction, ['suspend', 'ban'], true)) {
            $newStatus = $moderateAction === 'ban' ? 'banned' : 'suspended';
            $targetUid = (int) $report['reported_user_id'];
            $pdo->prepare('UPDATE users SET status = :st, suspension_reason = :r, is_online = 0 WHERE id = :uid')
                ->execute(['st' => $newStatus, 'r' => $notes ?: 'Moderation action following report #' . $reportId, 'uid' => $targetUid]);
            $pdo->prepare('UPDATE user_sessions SET is_revoked = 1, revoked_at = NOW(), ws_token_hash = NULL WHERE user_id = :uid AND is_revoked = 0')
                ->execute(['uid' => $targetUid]);
            WebSocketBridge::forceDisconnect($targetUid, null, "Account {$newStatus}");
        }

        Admin::logAction(
            $pdo,
            (int) $admin['id'],
            'resolve_report',
            'report',
            (string) $reportId,
            "Marked report #{$reportId} as {$status}" . ($moderateAction !== 'none' ? " and applied {$moderateAction} to user #{$report['reported_user_id']}" : '')
        );

        json_response(['ok' => true, 'report_id' => $reportId, 'status' => $status]);
    }

    public static function listAuditLogs(array $admin): void
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query(
            'SELECT a.id, a.action_type, a.target_type, a.target_id, a.description, a.ip_address, a.created_at,
                    u.username AS admin_username, u.full_name AS admin_name
             FROM admin_actions a
             INNER JOIN admin_users u ON u.id = a.admin_id
             ORDER BY a.created_at DESC
             LIMIT 100'
        );
        json_response(['ok' => true, 'actions' => $stmt->fetchAll() ?: []]);
    }

    public static function updateSettings(array $admin): void
    {
        $body = read_json_body();
        $hours = (int) ($body['message_retention_hours'] ?? 72);
        if ($hours < 1 || $hours > 8760) {
            json_response(['ok' => false, 'error' => 'Retention hours must be between 1 and 8760 hours.'], 422);
        }

        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, updated_by) VALUES ("message_retention_hours", :val, :aid)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
        )->execute(['val' => (string) $hours, 'aid' => $admin['id']]);

        Admin::logAction($pdo, (int) $admin['id'], 'update_retention', 'settings', 'message_retention_hours', "Updated automatic message expiration period to {$hours} hours");

        json_response(['ok' => true, 'message_retention_hours' => $hours]);
    }

    public static function runCleanupNow(array $admin): void
    {
        $pdo = Database::getConnection();
        $result = MessageCleanupService::purgeExpired($pdo);
        Admin::logAction(
            $pdo,
            (int) $admin['id'],
            'manual_message_cleanup',
            'system',
            'messages',
            "Manual expiration cleanup removed {$result['deleted_messages']} message(s) and {$result['deleted_files']} file(s)."
        );
        json_response(['ok' => true, 'cleanup' => $result]);
    }
}
