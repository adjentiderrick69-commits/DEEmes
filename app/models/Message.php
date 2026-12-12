<?php
declare(strict_types=1);

namespace App\Models;

use App\Services\SecurityService;
use App\Services\UploadService;
use PDO;
use RuntimeException;

final class Message
{
    public static function getRetentionHours(PDO $pdo): int
    {
        try {
            $stmt = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = "message_retention_hours" LIMIT 1');
            $stmt->execute();
            $val = $stmt->fetchColumn();
            if ($val !== false && (int) $val >= 1) {
                return (int) $val;
            }
        } catch (\Throwable) {
            // fallback to env default
        }
        return (int) app_config('retention.default_hours', 72);
    }

    public static function create(
        PDO $pdo,
        int $conversationId,
        int $senderId,
        string $messageType,
        ?string $body = null,
        ?int $replyToId = null,
        ?int $stickerId = null,
        ?array $attachmentMeta = null,
        ?int $voiceDuration = null
    ): array {
        if ($replyToId !== null) {
            $chkReply = $pdo->prepare('SELECT id FROM messages WHERE id = :id AND conversation_id = :cid AND expires_at > NOW() LIMIT 1');
            $chkReply->execute(['id' => $replyToId, 'cid' => $conversationId]);
            if (!$chkReply->fetch()) {
                $replyToId = null;
            }
        }

        if ($stickerId !== null) {
            $chkSticker = $pdo->prepare('SELECT id FROM stickers WHERE id = :id AND is_active = 1 LIMIT 1');
            $chkSticker->execute(['id' => $stickerId]);
            if (!$chkSticker->fetch()) {
                throw new RuntimeException('Selected sticker is unavailable.');
            }
        }

        $cleanBody = $body !== null ? SecurityService::sanitizePlainText($body, 4000) : null;
        if ($messageType === 'text' && ($cleanBody === null || $cleanBody === '')) {
            throw new RuntimeException('Message text cannot be empty.');
        }

        $retentionHours = self::getRetentionHours($pdo);
        $expiresAt = date('Y-m-d H:i:s', time() + ($retentionHours * 3600));

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO messages (conversation_id, sender_id, reply_to_message_id, sticker_id, message_type, body, status, expires_at)
                 VALUES (:cid, :sid, :reply, :sticker, :mtype, :body, "sent", :exp)'
            );
            $ins->execute([
                'cid' => $conversationId,
                'sid' => $senderId,
                'reply' => $replyToId,
                'sticker' => $stickerId,
                'mtype' => $messageType,
                'body' => $cleanBody,
                'exp' => $expiresAt,
            ]);
            $messageId = (int) $pdo->lastInsertId();

            if ($attachmentMeta !== null) {
                $insAtt = $pdo->prepare(
                    'INSERT INTO message_attachments
                     (message_id, original_name, stored_name, storage_path, mime_type, file_size, duration_seconds, width, height)
                     VALUES (:mid, :oname, :sname, :spath, :mime, :fsize, :dur, :w, :h)'
                );
                $insAtt->execute([
                    'mid' => $messageId,
                    'oname' => $attachmentMeta['original_name'],
                    'sname' => $attachmentMeta['stored_name'],
                    'spath' => $attachmentMeta['storage_path'],
                    'mime' => $attachmentMeta['mime_type'],
                    'fsize' => $attachmentMeta['file_size'],
                    'dur' => $voiceDuration,
                    'w' => $attachmentMeta['width'] ?? null,
                    'h' => $attachmentMeta['height'] ?? null,
                ]);
            }

            $pdo->prepare('UPDATE conversations SET last_message_id = :mid, last_message_at = NOW() WHERE id = :cid')
                ->execute(['mid' => $messageId, 'cid' => $conversationId]);

            // Increment unread count for other participant(s)
            $pdo->prepare('UPDATE conversation_members SET unread_count = unread_count + 1 WHERE conversation_id = :cid AND user_id != :sid')
                ->execute(['cid' => $conversationId, 'sid' => $senderId]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::findDetailedById($pdo, $messageId) ?? throw new RuntimeException('Failed to load created message.');
    }

    public static function listForConversation(PDO $pdo, int $conversationId, int $limit = 60, ?int $beforeId = null): array
    {
        $limit = max(1, min(100, $limit));
        $sql = 'SELECT m.id FROM messages m WHERE m.conversation_id = :cid AND m.expires_at > NOW()';
        $params = ['cid' => $conversationId];

        if ($beforeId !== null && $beforeId > 0) {
            $sql .= ' AND m.id < :before_id';
            $params['before_id'] = $beforeId;
        }

        $sql .= ' ORDER BY m.id DESC LIMIT ' . $limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if (empty($ids)) {
            return [];
        }

        $ids = array_reverse($ids);
        return self::hydrateMessages($pdo, $ids);
    }

    public static function findDetailedById(PDO $pdo, int $messageId): ?array
    {
        $hydrated = self::hydrateMessages($pdo, [$messageId]);
        return $hydrated[0] ?? null;
    }

    public static function hydrateMessages(PDO $pdo, array $messageIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $pdo->prepare(
            "SELECT m.id, m.conversation_id, m.sender_id, m.reply_to_message_id, m.sticker_id,
                    m.message_type, m.body, m.status, m.is_deleted, m.deleted_at, m.created_at, m.expires_at,
                    u.display_name AS sender_name, u.user_code AS sender_code,
                    up.avatar_path AS sender_avatar_path, up.google_avatar_url AS sender_google_avatar_url,
                    s.slug AS sticker_slug, s.title AS sticker_title, s.file_path AS sticker_file_path, s.is_animated AS sticker_animated,
                    rm.id AS reply_id, rm.sender_id AS reply_sender_id, rm.message_type AS reply_type,
                    rm.body AS reply_body, rm.is_deleted AS reply_is_deleted, ru.display_name AS reply_sender_name
             FROM messages m
             INNER JOIN users u ON u.id = m.sender_id
             LEFT JOIN user_profiles up ON up.user_id = u.id
             LEFT JOIN stickers s ON s.id = m.sticker_id
             LEFT JOIN messages rm ON rm.id = m.reply_to_message_id AND rm.expires_at > NOW()
             LEFT JOIN users ru ON ru.id = rm.sender_id
             WHERE m.id IN ({$placeholders})
             ORDER BY m.id ASC"
        );
        $stmt->execute($ids);
        $rows = $stmt->fetchAll() ?: [];

        // Attachments
        $attStmt = $pdo->prepare(
            "SELECT id, message_id, original_name, mime_type, file_size, duration_seconds, width, height
             FROM message_attachments
             WHERE message_id IN ({$placeholders})"
        );
        $attStmt->execute($ids);
        $attachmentsByMsg = [];
        foreach ($attStmt->fetchAll() as $att) {
            $mid = (int) $att['message_id'];
            $attachmentsByMsg[$mid][] = [
                'id' => (int) $att['id'],
                'original_name' => $att['original_name'],
                'mime_type' => $att['mime_type'],
                'file_size' => (int) $att['file_size'],
                'duration_seconds' => $att['duration_seconds'] !== null ? (int) $att['duration_seconds'] : null,
                'width' => $att['width'] !== null ? (int) $att['width'] : null,
                'height' => $att['height'] !== null ? (int) $att['height'] : null,
                'url' => app_url('api/media.php?type=attachment&id=' . (int) $att['id']),
                'download_url' => app_url('api/media.php?type=attachment&id=' . (int) $att['id'] . '&download=1'),
            ];
        }

        // Reactions
        $reactStmt = $pdo->prepare(
            "SELECT r.message_id, r.user_id, r.emoji, u.display_name
             FROM message_reactions r
             INNER JOIN users u ON u.id = r.user_id
             WHERE r.message_id IN ({$placeholders})
             ORDER BY r.created_at ASC"
        );
        $reactStmt->execute($ids);
        $reactionsByMsg = [];
        foreach ($reactStmt->fetchAll() as $rx) {
            $mid = (int) $rx['message_id'];
            $reactionsByMsg[$mid][] = [
                'user_id' => (int) $rx['user_id'],
                'display_name' => $rx['display_name'],
                'emoji' => $rx['emoji'],
            ];
        }

        $result = [];
        foreach ($rows as $row) {
            $mid = (int) $row['id'];
            $isDeleted = (int) $row['is_deleted'] === 1;

            $reply = null;
            if (!empty($row['reply_id'])) {
                $reply = [
                    'id' => (int) $row['reply_id'],
                    'sender_id' => (int) $row['reply_sender_id'],
                    'sender_name' => $row['reply_sender_name'],
                    'type' => $row['reply_type'],
                    'body' => (int) $row['reply_is_deleted'] === 1 ? 'Message deleted' : mb_substr((string) ($row['reply_body'] ?? ''), 0, 120),
                ];
            }

            $sticker = null;
            if (!$isDeleted && !empty($row['sticker_id']) && !empty($row['sticker_file_path'])) {
                $sticker = [
                    'id' => (int) $row['sticker_id'],
                    'slug' => $row['sticker_slug'],
                    'title' => $row['sticker_title'],
                    'url' => app_url($row['sticker_file_path']),
                    'is_animated' => (bool) $row['sticker_animated'],
                ];
            }

            $result[] = [
                'id' => $mid,
                'conversation_id' => (int) $row['conversation_id'],
                'sender_id' => (int) $row['sender_id'],
                'sender_name' => $row['sender_name'],
                'sender_code' => $row['sender_code'],
                'sender_avatar_url' => User::resolveAvatarUrl([
                    'id' => (int) $row['sender_id'],
                    'avatar_path' => $row['sender_avatar_path'] ?? null,
                    'google_avatar_url' => $row['sender_google_avatar_url'] ?? null,
                ]),
                'message_type' => $row['message_type'],
                'body' => $isDeleted ? null : $row['body'],
                'status' => $row['status'],
                'is_deleted' => $isDeleted,
                'reply_to' => $reply,
                'sticker' => $sticker,
                'attachments' => $isDeleted ? [] : ($attachmentsByMsg[$mid] ?? []),
                'reactions' => $isDeleted ? [] : ($reactionsByMsg[$mid] ?? []),
                'created_at' => $row['created_at'],
                'expires_at' => $row['expires_at'],
            ];
        }

        return $result;
    }

    public static function markConversationRead(PDO $pdo, int $conversationId, int $readerId): array
    {
        // Respect reader's read receipts preference for status upgrade, while still clearing unread_count
        $prefStmt = $pdo->prepare('SELECT show_read_receipts FROM user_profiles WHERE user_id = :uid LIMIT 1');
        $prefStmt->execute(['uid' => $readerId]);
        $showReadReceipts = ((int) $prefStmt->fetchColumn()) === 1;

        $msgStmt = $pdo->prepare(
            'SELECT id FROM messages
             WHERE conversation_id = :cid AND sender_id != :uid AND status != "read" AND expires_at > NOW()
             ORDER BY id ASC'
        );
        $msgStmt->execute(['cid' => $conversationId, 'uid' => $readerId]);
        $msgIds = array_map('intval', $msgStmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

        if (!empty($msgIds)) {
            $insRead = $pdo->prepare(
                'INSERT INTO message_reads (message_id, user_id, delivered_at, read_at)
                 VALUES (:mid, :uid, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE delivered_at = COALESCE(delivered_at, NOW()), read_at = NOW()'
            );
            foreach ($msgIds as $mid) {
                $insRead->execute(['mid' => $mid, 'uid' => $readerId]);
            }

            if ($showReadReceipts) {
                $placeholders = implode(',', array_fill(0, count($msgIds), '?'));
                $pdo->prepare("UPDATE messages SET status = 'read' WHERE id IN ({$placeholders})")->execute($msgIds);
            } else {
                $placeholders = implode(',', array_fill(0, count($msgIds), '?'));
                $pdo->prepare("UPDATE messages SET status = 'delivered' WHERE id IN ({$placeholders}) AND status = 'sent'")->execute($msgIds);
            }
        }

        $lastId = !empty($msgIds) ? end($msgIds) : null;
        $pdo->prepare(
            'UPDATE conversation_members
             SET unread_count = 0, last_read_message_id = COALESCE(:last_id, last_read_message_id)
             WHERE conversation_id = :cid AND user_id = :uid'
        )->execute(['last_id' => $lastId, 'cid' => $conversationId, 'uid' => $readerId]);

        return $showReadReceipts ? $msgIds : [];
    }

    public static function markMessageDelivered(PDO $pdo, int $messageId, int $recipientId): bool
    {
        $stmt = $pdo->prepare('SELECT sender_id, status FROM messages WHERE id = :mid LIMIT 1');
        $stmt->execute(['mid' => $messageId]);
        $msg = $stmt->fetch();
        if (!$msg || (int) $msg['sender_id'] === $recipientId) {
            return false;
        }

        $pdo->prepare(
            'INSERT INTO message_reads (message_id, user_id, delivered_at)
             VALUES (:mid, :uid, NOW())
             ON DUPLICATE KEY UPDATE delivered_at = COALESCE(delivered_at, NOW())'
        )->execute(['mid' => $messageId, 'uid' => $recipientId]);

        if ($msg['status'] === 'sent') {
            $pdo->prepare('UPDATE messages SET status = "delivered" WHERE id = :mid AND status = "sent"')
                ->execute(['mid' => $messageId]);
            return true;
        }
        return false;
    }

    public static function toggleReaction(PDO $pdo, int $messageId, int $userId, string $emoji): array
    {
        $emoji = SecurityService::sanitizePlainText($emoji, 16);
        if ($emoji === '') {
            throw new RuntimeException('Reaction emoji is required.');
        }

        $stmt = $pdo->prepare('SELECT id, emoji FROM message_reactions WHERE message_id = :mid AND user_id = :uid LIMIT 1');
        $stmt->execute(['mid' => $messageId, 'uid' => $userId]);
        $existing = $stmt->fetch();

        if ($existing) {
            if ($existing['emoji'] === $emoji) {
                // Remove reaction if clicking same emoji
                $pdo->prepare('DELETE FROM message_reactions WHERE id = :id')->execute(['id' => $existing['id']]);
            } else {
                // Change reaction
                $pdo->prepare('UPDATE message_reactions SET emoji = :emoji, created_at = NOW() WHERE id = :id')
                    ->execute(['emoji' => $emoji, 'id' => $existing['id']]);
            }
        } else {
            $pdo->prepare('INSERT INTO message_reactions (message_id, user_id, emoji) VALUES (:mid, :uid, :emoji)')
                ->execute(['mid' => $messageId, 'uid' => $userId, 'emoji' => $emoji]);
        }

        $rxStmt = $pdo->prepare(
            'SELECT r.user_id, r.emoji, u.display_name
             FROM message_reactions r
             INNER JOIN users u ON u.id = r.user_id
             WHERE r.message_id = :mid
             ORDER BY r.created_at ASC'
        );
        $rxStmt->execute(['mid' => $messageId]);
        return array_map(static fn (array $r): array => [
            'user_id' => (int) $r['user_id'],
            'display_name' => $r['display_name'],
            'emoji' => $r['emoji'],
        ], $rxStmt->fetchAll() ?: []);
    }

    public static function deleteByUser(PDO $pdo, int $messageId, int $userId): array
    {
        $stmt = $pdo->prepare('SELECT id, conversation_id, sender_id, is_deleted FROM messages WHERE id = :mid LIMIT 1');
        $stmt->execute(['mid' => $messageId]);
        $msg = $stmt->fetch();
        if (!$msg) {
            throw new RuntimeException('Message not found.');
        }
        if ((int) $msg['sender_id'] !== $userId) {
            throw new RuntimeException('You can only delete your own messages.');
        }

        // Delete physical attachment files immediately
        $attStmt = $pdo->prepare('SELECT storage_path FROM message_attachments WHERE message_id = :mid');
        $attStmt->execute(['mid' => $messageId]);
        foreach ($attStmt->fetchAll(PDO::FETCH_COLUMN) as $path) {
            UploadService::deleteStoredFile((string) $path);
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM message_attachments WHERE message_id = :mid')->execute(['mid' => $messageId]);
            $pdo->prepare('DELETE FROM message_reactions WHERE message_id = :mid')->execute(['mid' => $messageId]);
            $pdo->prepare(
                'UPDATE messages SET is_deleted = 1, body = NULL, sticker_id = NULL, deleted_at = NOW(), deleted_by = :uid WHERE id = :mid'
            )->execute(['uid' => $userId, 'mid' => $messageId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'message_id' => (int) $msg['id'],
            'conversation_id' => (int) $msg['conversation_id'],
        ];
    }
}
