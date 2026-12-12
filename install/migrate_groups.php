<?php
declare(strict_types=1);

/**
 * DEE MESSAGING - Idempotent Database Migration: Groups Support
 *
 * Safely upgrades existing `conversations` and `conversation_members` tables
 * to support creating, discovering, joining, and managing group chats.
 *
 * Usage:
 *   php install/migrate_groups.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Migration script must be run via CLI.\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Config\Database;

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col LIMIT 1'
    );
    $stmt->execute(['tbl' => $table, 'col' => $column]);
    return $stmt->fetchColumn() !== false;
}

function indexExists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND INDEX_NAME = :idx LIMIT 1'
    );
    $stmt->execute(['tbl' => $table, 'idx' => $index]);
    return $stmt->fetchColumn() !== false;
}

function constraintExists(PDO $pdo, string $table, string $constraint): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND CONSTRAINT_NAME = :cname LIMIT 1'
    );
    $stmt->execute(['tbl' => $table, 'cname' => $constraint]);
    return $stmt->fetchColumn() !== false;
}

try {
    $pdo = Database::getConnection();
    echo "=== DEE MESSAGING Groups Migration ===\n";

    // 1. Update conversations.type ENUM to include 'group' and make direct_pair_key nullable
    $pdo->exec("ALTER TABLE conversations MODIFY COLUMN type ENUM('private', 'group') NOT NULL DEFAULT 'private'");
    $pdo->exec("ALTER TABLE conversations MODIFY COLUMN direct_pair_key VARCHAR(64) NULL");
    echo "[OK] Updated conversations.type and conversations.direct_pair_key.\n";

    // 2. Add group metadata columns to conversations
    $convColumns = [
        'name' => "ALTER TABLE conversations ADD COLUMN name VARCHAR(100) NULL AFTER direct_pair_key",
        'description' => "ALTER TABLE conversations ADD COLUMN description VARCHAR(300) NULL AFTER name",
        'group_avatar_path' => "ALTER TABLE conversations ADD COLUMN group_avatar_path VARCHAR(255) NULL AFTER description",
        'invite_code' => "ALTER TABLE conversations ADD COLUMN invite_code VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL AFTER group_avatar_path",
        'is_public' => "ALTER TABLE conversations ADD COLUMN is_public TINYINT(1) NOT NULL DEFAULT 1 AFTER invite_code",
        'created_by' => "ALTER TABLE conversations ADD COLUMN created_by BIGINT UNSIGNED NULL AFTER is_public",
    ];

    foreach ($convColumns as $col => $sql) {
        if (!columnExists($pdo, 'conversations', $col)) {
            $pdo->exec($sql);
            echo "[OK] Added conversations.{$col}.\n";
        }
    }

    if (!indexExists($pdo, 'conversations', 'uq_conversations_invite_code')) {
        $pdo->exec('ALTER TABLE conversations ADD UNIQUE KEY uq_conversations_invite_code (invite_code)');
        echo "[OK] Added unique index uq_conversations_invite_code.\n";
    }

    if (!indexExists($pdo, 'conversations', 'idx_conversations_group_discover')) {
        $pdo->exec('ALTER TABLE conversations ADD KEY idx_conversations_group_discover (type, is_public, name)');
        echo "[OK] Added index idx_conversations_group_discover.\n";
    }

    if (!constraintExists($pdo, 'conversations', 'fk_conversations_creator')) {
        $pdo->exec('ALTER TABLE conversations ADD CONSTRAINT fk_conversations_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL');
        echo "[OK] Added foreign key fk_conversations_creator.\n";
    }

    // 3. Add role column to conversation_members
    if (!columnExists($pdo, 'conversation_members', 'role')) {
        $pdo->exec("ALTER TABLE conversation_members ADD COLUMN role ENUM('owner', 'admin', 'member') NOT NULL DEFAULT 'member' AFTER user_id");
        echo "[OK] Added conversation_members.role.\n";
    }

    echo "Migration completed successfully!\n";
} catch (\Throwable $e) {
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
