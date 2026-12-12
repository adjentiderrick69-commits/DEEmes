<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Notification;
use App\Services\ChatLockService;
use App\Services\UploadService;
use App\Services\WebSocketBridge;

final class MessageController
{
    public static function list(array $user): void
    {
        $convId = (int) ($_GET['conversation_id'] ?? 0);
        $beforeId = isset($_GET['before_id']) ? (int) $_GET['before_id'] : null;
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 60;

        $pdo = Database::getConnection();
        self::assertConversationAccess($pdo, $convId, (int) $user['id']);

        $messages = Message::listForConversation($pdo, $convId, $limit, $beforeId);
        $readIds = Message::markConversationRead($pdo, $convId, (int) $user['id']);

        if (!empty($readIds)) {
            $otherIds = Conversation::getOtherMemberIds($pdo, $convId, (int) $user['id']);
            if (!empty($otherIds)) {
                WebSocketBridge::publish($otherIds, [
                    'type' => 'messages_read',
                    'conversation_id' => $convId,
                    'reader_id' => (int) $user['id'],
                    'message_ids' => $readIds,
                ]);
            }
        }

        json_response([
            'ok' => true,
            'conversation_id' => $convId,
            'retention_hours' => Message::getRetentionHours($pdo),
            'messages' => $messages,
        ]);
    }

    public static function sendTextOrSticker(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $type = (string) ($body['message_type'] ?? 'text');
        $text = isset($body['body']) ? (string) $body['body'] : null;
        $replyToId = !empty($body['reply_to_message_id']) ? (int) $body['reply_to_message_id'] : null;
        $stickerId = !empty($body['sticker_id']) ? (int) $body['sticker_id'] : null;

        if (!in_array($type, ['text', 'sticker'], true)) {
            json_response(['ok' => false, 'error' => 'Invalid message type for JSON endpoint.'], 422);
        }

        $pdo = Database::getConnection();
        $sendContext = self::assertCanSendMessage($pdo, $convId, (int) $user['id']);

        try {
            $message = Message::create($pdo, $convId, (int) $user['id'], $type, $text, $replyToId, $stickerId);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        self::dispatchNewMessageEvents($pdo, $user, $sendContext['conv'], $sendContext['recipient_ids'], $convId, $message);
        json_response(['ok' => true, 'message' => $message], 201);
    }

    public static function sendAttachment(array $user): void
    {
        $convId = (int) ($_POST['conversation_id'] ?? 0);
        $replyToId = !empty($_POST['reply_to_message_id']) ? (int) $_POST['reply_to_message_id'] : null;
        $caption = isset($_POST['body']) ? (string) $_POST['body'] : null;
        $hintType = isset($_POST['attachment_kind']) ? (string) $_POST['attachment_kind'] : null;
        $duration = isset($_POST['duration_seconds']) && is_numeric($_POST['duration_seconds'])
            ? max(0, (int) $_POST['duration_seconds'])
            : null;

        if (empty($_FILES['file'])) {
            json_response(['ok' => false, 'error' => 'No file uploaded.'], 400);
        }

        $pdo = Database::getConnection();
        $sendContext = self::assertCanSendMessage($pdo, $convId, (int) $user['id']);

        try {
            $saved = UploadService::saveMessageAttachment($_FILES['file'], $hintType);
            $message = Message::create(
                $pdo,
                $convId,
                (int) $user['id'],
                $saved['message_type'],
                $caption,
                $replyToId,
                null,
                $saved,
                $duration
            );
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        self::dispatchNewMessageEvents($pdo, $user, $sendContext['conv'], $sendContext['recipient_ids'], $convId, $message);
        json_response(['ok' => true, 'message' => $message], 201);
    }

    public static function markRead(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $pdo = Database::getConnection();
        self::assertConversationAccess($pdo, $convId, (int) $user['id']);

        $readIds = Message::markConversationRead($pdo, $convId, (int) $user['id']);
        $otherIds = Conversation::getOtherMemberIds($pdo, $convId, (int) $user['id']);
        if (!empty($otherIds) && !empty($readIds)) {
            WebSocketBridge::publish($otherIds, [
                'type' => 'messages_read',
                'conversation_id' => $convId,
                'reader_id' => (int) $user['id'],
                'message_ids' => $readIds,
            ]);
        }

        json_response(['ok' => true, 'read_message_ids' => $readIds]);
    }

    public static function react(array $user): void
    {
        $body = read_json_body();
        $messageId = (int) ($body['message_id'] ?? 0);
        $emoji = (string) ($body['emoji'] ?? '');

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT conversation_id FROM messages WHERE id = :mid AND is_deleted = 0 AND expires_at > NOW() LIMIT 1');
        $stmt->execute(['mid' => $messageId]);
        $convId = (int) ($stmt->fetchColumn() ?: 0);

        if ($convId <= 0) {
            json_response(['ok' => false, 'error' => 'Message not found or expired.'], 404);
        }
        self::assertConversationAccess($pdo, $convId, (int) $user['id']);

        try {
            $reactions = Message::toggleReaction($pdo, $messageId, (int) $user['id'], $emoji);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        $members = Conversation::getMemberIds($pdo, $convId);
        WebSocketBridge::publish($members, [
            'type' => 'message_reaction',
            'conversation_id' => $convId,
            'message_id' => $messageId,
            'reactions' => $reactions,
        ]);

        json_response(['ok' => true, 'message_id' => $messageId, 'reactions' => $reactions]);
    }

    public static function delete(array $user): void
    {
        $body = read_json_body();
        $messageId = (int) ($body['message_id'] ?? 0);
        $pdo = Database::getConnection();

        try {
            $deleted = Message::deleteByUser($pdo, $messageId, (int) $user['id']);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 403);
        }

        $members = Conversation::getMemberIds($pdo, (int) $deleted['conversation_id']);
        WebSocketBridge::publish($members, [
            'type' => 'message_deleted',
            'conversation_id' => (int) $deleted['conversation_id'],
            'message_id' => (int) $deleted['message_id'],
        ]);

        json_response(['ok' => true, 'deleted' => $deleted]);
    }

    private static function assertConversationAccess(\PDO $pdo, int $convId, int $userId): void
    {
        if ($convId <= 0 || !Conversation::isMember($pdo, $convId, $userId)) {
            json_response(['ok' => false, 'error' => 'Conversation not found.'], 404);
        }
        if (Conversation::isLockedForUser($pdo, $convId, $userId) && !ChatLockService::isUnlockedInSession()) {
            json_response(['ok' => false, 'error' => 'This conversation is locked. Enter your Chat Lock PIN to open it.', 'code' => 'LOCK_REQUIRED'], 403);
        }
    }

    private static function assertCanSendMessage(\PDO $pdo, int $convId, int $userId): array
    {
        self::assertConversationAccess($pdo, $convId, $userId);
        $conv = Conversation::findRawById($pdo, $convId);
        if (!$conv) {
            json_response(['ok' => false, 'error' => 'Conversation not found.'], 404);
        }

        if (($conv['type'] ?? 'private') === 'group') {
            return [
                'conv' => $conv,
                'recipient_ids' => Conversation::getOtherMemberIds($pdo, $convId, $userId),
            ];
        }

        $peerId = Conversation::getOtherMemberId($pdo, $convId, $userId);
        if (!$peerId) {
            json_response(['ok' => false, 'error' => 'Recipient not found.'], 404);
        }
        $block = Conversation::isBlockedBetween($pdo, $userId, $peerId);
        if ($block['blocked_by_me']) {
            json_response(['ok' => false, 'error' => 'You have blocked this user. Unblock them to send messages.'], 403);
        }
        if ($block['blocked_by_other']) {
            json_response(['ok' => false, 'error' => 'You cannot send messages to this user.'], 403);
        }
        return [
            'conv' => $conv,
            'recipient_ids' => [$peerId],
        ];
    }

    private static function dispatchNewMessageEvents(
        \PDO $pdo,
        array $sender,
        array $conv,
        array $recipientIds,
        int $convId,
        array $message
    ): void {
        $isGroup = ($conv['type'] ?? 'private') === 'group';
        $groupName = (string) ($conv['name'] ?? 'Group');
        $rawSummary = match ($message['message_type']) {
            'image' => 'Sent a photo',
            'video' => 'Sent a video',
            'voice' => 'Sent a voice note',
            'file' => 'Sent a file attachment',
            'sticker' => 'Sent a sticker',
            default => mb_substr((string) ($message['body'] ?? ''), 0, 120),
        };

        // Push to sender's other open tabs/devices
        WebSocketBridge::publish([(int) $sender['id']], [
            'type' => 'new_message',
            'conversation_id' => $convId,
            'message' => $message,
            'is_locked_for_recipient' => false,
        ]);

        if (empty($recipientIds)) {
            return;
        }

        // Batch-check which recipients have locked this conversation
        $ph = implode(',', array_fill(0, count($recipientIds), '?'));
        $lockStmt = $pdo->prepare(
            "SELECT user_id FROM locked_chats WHERE conversation_id = ? AND user_id IN ({$ph})"
        );
        $lockStmt->execute([$convId, ...$recipientIds]);
        $lockedUsers = array_flip(array_map('intval', $lockStmt->fetchAll(\PDO::FETCH_COLUMN) ?: []));

        // Batch-check which recipients have muted this conversation
        $muteStmt = $pdo->prepare(
            "SELECT user_id FROM conversation_members WHERE conversation_id = ? AND is_muted = 1 AND user_id IN ({$ph})"
        );
        $muteStmt->execute([$convId, ...$recipientIds]);
        $mutedUsers = array_flip(array_map('intval', $muteStmt->fetchAll(\PDO::FETCH_COLUMN) ?: []));

        foreach ($recipientIds as $recipientId) {
            $peerLocked = isset($lockedUsers[$recipientId]);
            $isMuted = isset($mutedUsers[$recipientId]);

            $notifTitle = $peerLocked
                ? 'DEE MESSAGING'
                : ($isGroup ? $groupName : (string) $sender['display_name']);
            $notifBody = $peerLocked
                ? 'New message in a locked chat'
                : ($isGroup ? ($sender['display_name'] . ': ' . $rawSummary) : $rawSummary);

            Notification::create($pdo, $recipientId, 'message', $notifTitle, $notifBody, $peerLocked, 'conversation', $convId);

            $peerPayload = [
                'type' => 'new_message',
                'conversation_id' => $convId,
                'is_locked_for_recipient' => $peerLocked,
                'notification' => $isMuted ? null : [
                    'title' => $notifTitle,
                    'body' => $notifBody,
                    'masked' => $peerLocked,
                ],
                'message' => $peerLocked ? [
                    'id' => $message['id'],
                    'conversation_id' => $convId,
                    'sender_id' => $message['sender_id'],
                    'message_type' => 'locked',
                    'body' => null,
                    'created_at' => $message['created_at'],
                ] : $message,
            ];

            WebSocketBridge::publish([$recipientId], $peerPayload);
        }
    }
}
