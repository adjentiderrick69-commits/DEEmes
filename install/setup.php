<?php
declare(strict_types=1);

/**
 * DEE MESSAGING - Secure CLI Installer & Database Provisioning Script
 *
 * Usage:
 *   php install/setup.php
 *   php install/setup.php --admin-user=admin --admin-email=admin@example.com --admin-name="Super Admin" --admin-pass="YourStrongPass123!"
 *
 * Actions:
 *   1. Creates the MySQL database if it does not exist.
 *   2. Imports database/schema.sql (all 21+ tables with constraints & indexes).
 *   3. Imports database/seed.sql (default verification badges, stickers, 72h retention).
 *   4. Securely provisions the initial Super Administrator account (no hardcoded passwords).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Installer must be run via CLI for security.\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\SecurityService;

$opts = getopt('', [
    'admin-user::',
    'admin-email::',
    'admin-name::',
    'admin-pass::',
    'skip-admin',
]);

$dbCfg = app_config('db');
$rootDir = dirname(__DIR__);

echo "=== DEE MESSAGING Installer ===\n";

try {
    // 1. Connect to MySQL server & ensure database exists
    $serverDsn = sprintf('mysql:host=%s;port=%d;charset=%s', $dbCfg['host'], $dbCfg['port'], $dbCfg['charset']);
    $pdoServer = new PDO($serverDsn, $dbCfg['user'], $dbCfg['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $dbNameSafe = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $dbCfg['name']);
    $pdoServer->exec("CREATE DATABASE IF NOT EXISTS `{$dbNameSafe}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    echo "[OK] Database `{$dbNameSafe}` verified.\n";

    // 2. Connect to target database and apply schema.sql + seed.sql
    $dbDsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $dbCfg['host'], $dbCfg['port'], $dbNameSafe, $dbCfg['charset']);
    $pdo = new PDO($dbDsn, $dbCfg['user'], $dbCfg['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    executeSqlFile($pdo, $rootDir . '/database/schema.sql');
    echo "[OK] Schema applied (database/schema.sql).\n";

    executeSqlFile($pdo, $rootDir . '/database/seed.sql');
    echo "[OK] Default verification badges, animated stickers, and settings seeded.\n";

    // 3. Ensure storage directories exist
    foreach (['storage/uploads/messages', 'storage/uploads/voice', 'storage/uploads/avatars', 'storage/cache', 'storage/logs'] as $dir) {
        $full = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dir);
        if (!is_dir($full)) {
            mkdir($full, 0755, true);
        }
    }
    echo "[OK] Private storage directories ready.\n";

    // 4. Create initial Super Admin if none exists and not skipped
    if (!isset($opts['skip-admin'])) {
        $existingAdmins = (int) $pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
        if ($existingAdmins > 0 && empty($opts['admin-user'])) {
            echo "[INFO] {$existingAdmins} administrator account(s) already exist. Use install/create_admin.php to add another.\n";
        } else {
            $username = (string) ($opts['admin-user'] ?? promptCli('Initial Super Admin Username: '));
            $email = (string) ($opts['admin-email'] ?? promptCli('Initial Super Admin Email: '));
            $fullName = (string) ($opts['admin-name'] ?? promptCli('Full Name [Platform Administrator]: ', 'Platform Administrator'));
            $password = (string) ($opts['admin-pass'] ?? promptCli('Strong Password (min 10 chars): '));

            if (strlen($password) < 10) {
                throw new RuntimeException('Administrator password must be at least 10 characters long.');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Please enter a valid administrator email address.');
            }

            $hash = SecurityService::hashPassword($password);
            $stmt = $pdo->prepare(
                'INSERT INTO admin_users (username, email, full_name, password_hash, role, is_active)
                 VALUES (:u, :e, :fn, :ph, "super_admin", 1)'
            );
            $stmt->execute([
                'u' => $username,
                'e' => strtolower($email),
                'fn' => $fullName,
                'ph' => $hash,
            ]);
            echo "[OK] Super Administrator '{$username}' created securely.\n";
        }
    }

    echo "\nInstallation complete! Next steps:\n";
    echo "1. Copy .env.example to .env and configure GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET, and APP_KEY.\n";
    echo "2. Start the WebSocket server: php websocket/server.php\n";
    echo "3. Schedule cron/cleanup_expired_messages.php every 15 minutes.\n";
} catch (\Throwable $e) {
    fwrite(STDERR, "[ERROR] " . $e->getMessage() . PHP_EOL);
    exit(1);
}

function executeSqlFile(PDO $pdo, string $filePath): void
{
    $sql = file_get_contents($filePath);
    if ($sql === false) {
        throw new RuntimeException("Unable to read SQL file: {$filePath}");
    }
    // Strip -- single-line comments and split on semicolon line endings
    $lines = preg_split('/\R/', $sql) ?: [];
    $buffer = '';
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $buffer .= $line . "\n";
        if (str_ends_with($trimmed, ';')) {
            $pdo->exec($buffer);
            $buffer = '';
        }
    }
    if (trim($buffer) !== '') {
        $pdo->exec($buffer);
    }
}

function promptCli(string $label, string $default = ''): string
{
    echo $label;
    $line = fgets(STDIN);
    $val = $line !== false ? trim($line) : '';
    return $val !== '' ? $val : $default;
}
