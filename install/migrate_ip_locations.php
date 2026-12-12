<?php
declare(strict_types=1);

/**
 * DEE MESSAGING - Idempotent Database Migration: Approximate IP Device Locations
 *
 * Safely extends `devices` and creates `device_login_locations` and `ip_location_cache`
 * without deleting or overwriting any existing user or device records.
 *
 * Usage:
 *   php install/migrate_ip_locations.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Migration script must be run via CLI.\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Config\Database;

function ipLocColumnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col LIMIT 1'
    );
    $stmt->execute(['tbl' => $table, 'col' => $column]);
    return $stmt->fetchColumn() !== false;
}

function ipLocIndexExists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND INDEX_NAME = :idx LIMIT 1'
    );
    $stmt->execute(['tbl' => $table, 'idx' => $index]);
    return $stmt->fetchColumn() !== false;
}

try {
    $pdo = Database::getConnection();
    echo "=== DEE MESSAGING Approximate IP Locations Migration ===\n";

    // 1. Safely extend existing `devices` table
    $deviceColumns = [
        'country' => 'ALTER TABLE devices ADD COLUMN country VARCHAR(100) NULL AFTER ip_address',
        'country_code' => 'ALTER TABLE devices ADD COLUMN country_code VARCHAR(8) NULL AFTER country',
        'continent' => 'ALTER TABLE devices ADD COLUMN continent VARCHAR(64) NULL AFTER country_code',
        'continent_code' => 'ALTER TABLE devices ADD COLUMN continent_code VARCHAR(8) NULL AFTER continent',
        'asn' => 'ALTER TABLE devices ADD COLUMN asn VARCHAR(32) NULL AFTER continent_code',
        'as_name' => 'ALTER TABLE devices ADD COLUMN as_name VARCHAR(200) NULL AFTER asn',
        'as_domain' => 'ALTER TABLE devices ADD COLUMN as_domain VARCHAR(150) NULL AFTER as_name',
        'location_updated_at' => 'ALTER TABLE devices ADD COLUMN location_updated_at DATETIME NULL AFTER as_domain',
    ];

    foreach ($deviceColumns as $col => $sql) {
        if (!ipLocColumnExists($pdo, 'devices', $col)) {
            $pdo->exec($sql);
            echo "[OK] Added devices.{$col}.\n";
        }
    }

    if (!ipLocIndexExists($pdo, 'devices', 'idx_devices_country_code')) {
        $pdo->exec('ALTER TABLE devices ADD KEY idx_devices_country_code (country_code)');
        echo "[OK] Added index idx_devices_country_code on devices.\n";
    }

    // 2. Create `device_login_locations` history table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS device_login_locations (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            device_id BIGINT UNSIGNED NULL,
            session_id BIGINT UNSIGNED NULL,
            ip_address VARCHAR(45) NOT NULL,
            country VARCHAR(100) NULL,
            country_code VARCHAR(8) NULL,
            continent VARCHAR(64) NULL,
            continent_code VARCHAR(8) NULL,
            asn VARCHAR(32) NULL,
            as_name VARCHAR(200) NULL,
            as_domain VARCHAR(150) NULL,
            lookup_status ENUM('ok', 'private_ip', 'not_configured', 'rate_limited', 'failed') NOT NULL DEFAULT 'ok',
            login_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_dll_user_login (user_id, login_at),
            KEY idx_dll_device_seen (device_id, last_seen_at),
            KEY idx_dll_session (session_id),
            KEY idx_dll_country_login (country_code, login_at),
            KEY idx_dll_ip (ip_address),
            KEY idx_dll_last_seen (last_seen_at),
            CONSTRAINT fk_dll_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_dll_device FOREIGN KEY (device_id) REFERENCES devices (id) ON DELETE SET NULL,
            CONSTRAINT fk_dll_session FOREIGN KEY (session_id) REFERENCES user_sessions (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "[OK] Verified table device_login_locations.\n";

    // 3. Create `ip_location_cache` table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ip_location_cache (
            ip_address VARCHAR(45) NOT NULL,
            country VARCHAR(100) NULL,
            country_code VARCHAR(8) NULL,
            continent VARCHAR(64) NULL,
            continent_code VARCHAR(8) NULL,
            asn VARCHAR(32) NULL,
            as_name VARCHAR(200) NULL,
            as_domain VARCHAR(150) NULL,
            lookup_status ENUM('ok', 'private_ip', 'rate_limited', 'failed') NOT NULL DEFAULT 'ok',
            fetched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            PRIMARY KEY (ip_address),
            KEY idx_ip_cache_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "[OK] Verified table ip_location_cache.\n";

    echo "IP locations migration completed successfully!\n";
} catch (\Throwable $e) {
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
