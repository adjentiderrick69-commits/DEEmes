<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Config\Database;

final class AdminAuthMiddleware
{
    public static function requireAdmin(bool $asJson = true, array $allowedRoles = ['super_admin', 'moderator', 'support']): array
    {
        start_secure_session();
        $adminId = (int) ($_SESSION['admin_id'] ?? 0);

        if ($adminId <= 0) {
            self::reject($asJson, 'Administrator authentication required.');
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, username, email, full_name, role, is_active, last_login_at
             FROM admin_users
             WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $adminId]);
        $admin = $stmt->fetch();

        if (!$admin || (int) $admin['is_active'] !== 1) {
            unset($_SESSION['admin_id'], $_SESSION['admin_role']);
            self::reject($asJson, 'Administrator session invalid or deactivated.');
        }

        if (!empty($allowedRoles) && !in_array($admin['role'], $allowedRoles, true)) {
            if ($asJson) {
                json_response(['ok' => false, 'error' => 'Insufficient administrator permissions.'], 403);
            }
            http_response_code(403);
            echo '403 Forbidden: Insufficient permissions.';
            exit;
        }

        return $admin;
    }

    private static function reject(bool $asJson, string $message): never
    {
        if ($asJson) {
            json_response(['ok' => false, 'error' => $message, 'code' => 'ADMIN_UNAUTHORIZED'], 401);
        }
        header('Location: ' . app_url('admin/login.php'));
        exit;
    }
}
