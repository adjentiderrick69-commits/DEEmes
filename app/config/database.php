<?php
declare(strict_types=1);

namespace App\Config;

use PDO;
use PDOException;
use RuntimeException;

final class Database
{
    private static ?PDO $pdo = null;
    private static bool $schemaChecked = false;

    public static function getConnection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $cfg = app_config('db');
        $dbName = preg_replace('/[^a-zA-Z0-9_]/', '', (string) $cfg['name']) ?: 'dee_messaging';
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            $cfg['port'],
            $dbName,
            $cfg['charset']
        );

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ];

        try {
            self::$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], $options);
            self::ensureSchemaBootstrapped(self::$pdo);
        } catch (PDOException $e) {
            // Auto-create database & schema on first launch on XAMPP / fresh MySQL
            if (str_contains($e->getMessage(), '1049') || str_contains(strtolower($e->getMessage()), 'unknown database')) {
                try {
                    $serverDsn = sprintf('mysql:host=%s;port=%d;charset=%s', $cfg['host'], $cfg['port'], $cfg['charset']);
                    $serverPdo = new PDO($serverDsn, $cfg['user'], $cfg['pass'], [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    ]);
                    $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                    self::$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], $options);
                    self::ensureSchemaBootstrapped(self::$pdo, true);
                    return self::$pdo;
                } catch (\Throwable $initErr) {
                    error_log('[DEE MESSAGING DB AUTO-INIT ERROR] ' . $initErr->getMessage());
                }
            }

            error_log('[DEE MESSAGING DB ERROR] ' . $e->getMessage());
            throw new RuntimeException('Database connection failed. Ensure MySQL is running in XAMPP.');
        }

        return self::$pdo;
    }

    private static function ensureSchemaBootstrapped(PDO $pdo, bool $force = false): void
    {
        if (self::$schemaChecked && !$force) {
            return;
        }
        self::$schemaChecked = true;

        try {
            if (!$force) {
                $exists = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
                if ($exists !== false) {
                    return;
                }
            }

            $root = (string) app_config('app.root_path', dirname(__DIR__, 2));
            foreach (['database/schema.sql', 'database/seed.sql'] as $relPath) {
                $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
                if (!is_file($file)) {
                    continue;
                }
                $sql = file_get_contents($file);
                if ($sql === false) {
                    continue;
                }
                $lines = preg_split('/\R/', $sql) ?: [];
                $buf = '';
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                        continue;
                    }
                    $buf .= $line . "\n";
                    if (str_ends_with($trimmed, ';')) {
                        $pdo->exec($buf);
                        $buf = '';
                    }
                }
                if (trim($buf) !== '') {
                    $pdo->exec($buf);
                }
            }
        } catch (\Throwable $e) {
            error_log('[DEE MESSAGING SCHEMA BOOTSTRAP NOTE] ' . $e->getMessage());
        }
    }

    public static function resetConnection(): void
    {
        self::$pdo = null;
        self::$schemaChecked = false;
    }
}
