<?php
declare(strict_types=1);

/**
 * DEE MESSAGING - CLI Administrator Account Creator
 * Usage:
 *   php install/create_admin.php --username=mod1 --email=mod@example.com --name="Moderator" --role=moderator --password="StrongPassword123!"
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Config\Database;
use App\Services\SecurityService;

$opts = getopt('', ['username:', 'email:', 'name::', 'role::', 'password:']);

$username = trim((string) ($opts['username'] ?? ''));
$email = strtolower(trim((string) ($opts['email'] ?? '')));
$fullName = trim((string) ($opts['name'] ?? $username));
$role = (string) ($opts['role'] ?? 'super_admin');
$password = (string) ($opts['password'] ?? '');

if ($username === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
    fwrite(STDERR, "Usage: php install/create_admin.php --username=<user> --email=<email> --password=<min10chars> [--name=<name>] [--role=super_admin|moderator|support]\n");
    exit(1);
}
if (!in_array($role, ['super_admin', 'moderator', 'support'], true)) {
    fwrite(STDERR, "Invalid role. Allowed: super_admin, moderator, support\n");
    exit(1);
}

$pdo = Database::getConnection();
$stmt = $pdo->prepare(
    'INSERT INTO admin_users (username, email, full_name, password_hash, role, is_active)
     VALUES (:u, :e, :fn, :ph, :r, 1)'
);
$stmt->execute([
    'u' => $username,
    'e' => $email,
    'fn' => $fullName,
    'ph' => SecurityService::hashPassword($password),
    'r' => $role,
]);

echo "[OK] Created {$role} account '{$username}' ({$email}).\n";
