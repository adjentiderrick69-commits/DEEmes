<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Conversation;
use App\Models\Message;
use PDO;

/**
 * Permanently deletes messages older than the configured retention period (default 72 hours / 3 days),
 * removes their physical attachment files from disk, repairs conversation last_message pointers,
 * and broadcasts real-time expiration events to connected participants.
 */
final class MessageCleanupService
{
    public static function purgeExpired(PDO $pdo): array
    {
        $retentionHours = Message::getRetentionHours($pdo);
        $cutoff = date('Y-m-d H:i:s', time() - ($retentionHours * 3600));

        // Select expired messages either by stored expires_at OR by current admin retention_hours policy
        $stmt = $pdo->prepare(
            'SELECT id, conversation_id
             FROM messages
             WHERE expires_at <= NOW() OR created_at <= :cutoff
             LIMIT 2000'
        );
        $stmt->execute(['cutoff' => $cutoff]);
        $expiredRows = $stmt->fetchAll() ?: [];

        if (empty($expiredRows)) {
            self::recordRunMetadata($pdo, 0);
            return ['deleted_messages' => 0, 'deleted_files' => 0, 'retention_hours' => $retentionHours];
        }

        $expiredIds = array_map(static fn (array $r): int => (int) $r['id'], $expiredRows);
        $affectedByConv = [];
        foreach ($expiredRows as $r) {
            $affectedByConv[(int) $r['conversation_id']][] = (int) $r['id'];
        }

        $placeholders = implode(',', array_fill(0, count($expiredIds), '?'));

        // 1. Delete associated physical files from storage
        $attStmt = $pdo->prepare("SELECT storage_path FROM message_attachments WHERE message_id IN ({$placeholders})");
        $attStmt->execute($expiredIds);
        $deletedFiles = 0;
        foreach ($attStmt->fetchAll(PDO::FETCH_COLUMN) as $path) {
            if ($path) {
                UploadService::deleteStoredFile((string) $path);
                $deletedFiles++;
            }
        }

        // 2. Delete expired messages from MySQL (cascades attachments, reactions, reads)
        $pdo->beginTransaction();
        try {
            $delStmt = $pdo->prepare("DELETE FROM messages WHERE id IN ({$placeholders})");
            $delStmt->execute($expiredIds);
            $deletedCount = $delStmt->rowCount();

            // 3. Repair last_message_id on affected conversations
            $latestStmt = $pdo->prepare(
                'SELECT id, created_at FROM messages WHERE conversation_id = :cid AND expires_at > NOW() ORDER BY id DESC LIMIT 1'
            );
            $updConv = $pdo->prepare(
                'UPDATE conversations SET last_message_id = :lmid, last_message_at = :lmat WHERE id = :cid'
            );
            foreach (array_keys($affectedByConv) as $convId) {
                $latestStmt->execute(['cid' => $convId]);
                $latest = $latestStmt->fetch();
                $updConv->execute([
                    'lmid' => $latest ? (int) $latest['id'] : null,
                    'lmat' => $latest ? $latest['created_at'] : null,
                    'cid' => $convId,
                ]);
            }

            // 4. Clean stale rate_limits rows (>24h old)
            $pdo->prepare('DELETE FROM rate_limits WHERE window_start < :old')->execute(['old' => time() - 86400]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // 5. Notify connected clients in affected conversations so expired messages vanish live
        foreach ($affectedByConv as $convId => $msgIds) {
            $members = Conversation::getMemberIds($pdo, $convId);
            WebSocketBridge::publish($members, [
                'type' => 'messages_expired',
                'conversation_id' => $convId,
                'message_ids' => $msgIds,
            ]);
        }

        self::recordRunMetadata($pdo, $deletedCount);

        return [
            'deleted_messages' => $deletedCount,
            'deleted_files' => $deletedFiles,
            'affected_conversations' => count($affectedByConv),
            'retention_hours' => $retentionHours,
        ];
    }

    private static function recordRunMetadata(PDO $pdo, int $deletedCount): void
    {
        $up = $pdo->prepare(
            'INSERT INTO app_settings (setting_key, setting_value) VALUES (:k, :v)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $up->execute(['k' => 'last_cleanup_at', 'v' => date('Y-m-d H:i:s')]);
        $up->execute(['k' => 'last_cleanup_deleted_count', 'v' => (string) $deletedCount]);
    }
}
