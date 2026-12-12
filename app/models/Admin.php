<?php
declare(strict_types=1);

namespace App\Models;

use PDO;

final class Admin
{
    public static function logAction(
        PDO $pdo,
        int $adminId,
        string $actionType,
        string $targetType,
        string $targetId,
        string $description,
        ?array $metadata = null
    ): void {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_actions (admin_id, action_type, target_type, target_id, description, metadata_json, ip_address)
             VALUES (:aid, :atype, :ttype, :tid, :desc, :meta, :ip)'
        );
        $stmt->execute([
            'aid' => $adminId,
            'atype' => $actionType,
            'ttype' => $targetType,
            'tid' => $targetId,
            'desc' => mb_substr($description, 0, 500),
            'meta' => $metadata ? json_encode($metadata, JSON_UNESCAPED_UNICODE) : null,
            'ip' => get_client_ip(),
        ]);
    }

    public static function getDashboardStats(PDO $pdo): array
    {
        $totalUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $activeUsers = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE status = "active" AND last_seen_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)')->fetchColumn();
        $onlineUsers = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE is_online = 1')->fetchColumn();
        $suspendedUsers = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE status IN ("suspended", "banned")')->fetchColumn();
        $totalMessages = (int) $pdo->query('SELECT COUNT(*) FROM messages WHERE expires_at > NOW()')->fetchColumn();
        $totalReportedUsers = (int) $pdo->query('SELECT COUNT(DISTINCT reported_user_id) FROM message_reports WHERE status IN ("pending", "reviewed")')->fetchColumn();
        $pendingReports = (int) $pdo->query('SELECT COUNT(*) FROM message_reports WHERE status = "pending"')->fetchColumn();
        $activeDevices = (int) $pdo->query('SELECT COUNT(DISTINCT device_id) FROM user_sessions WHERE is_revoked = 0 AND expires_at > NOW()')->fetchColumn();
        $bannedDevices = (int) $pdo->query('SELECT COUNT(*) FROM devices WHERE is_banned = 1')->fetchColumn();

        $settingsRows = $pdo->query('SELECT setting_key, setting_value FROM app_settings')->fetchAll() ?: [];
        $settings = [];
        foreach ($settingsRows as $r) {
            $settings[$r['setting_key']] = $r['setting_value'];
        }

        return [
            'total_users' => $totalUsers,
            'active_users' => $activeUsers,
            'inactive_users' => max(0, $totalUsers - $activeUsers),
            'online_users' => $onlineUsers,
            'total_messages' => $totalMessages,
            'total_reported_users' => $totalReportedUsers,
            'pending_reports' => $pendingReports,
            'suspended_users' => $suspendedUsers,
            'active_devices' => $activeDevices,
            'banned_devices' => $bannedDevices,
            'message_retention_hours' => (int) ($settings['message_retention_hours'] ?? app_config('retention.default_hours', 72)),
            'last_cleanup_at' => $settings['last_cleanup_at'] ?? '',
            'last_cleanup_deleted_count' => (int) ($settings['last_cleanup_deleted_count'] ?? 0),
        ];
    }
}
