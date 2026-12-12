<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\Conversation;
use App\Models\Notification;
use App\Models\User;
use App\Services\ChatLockService;

final class ConversationController
{
    public static function index(array $user): void
    {
        $pdo = Database::getConnection();
        $scope = (string) ($_GET['scope'] ?? 'unlocked');
        $unlocked = ChatLockService::isUnlockedInSession();

        if ($scope === 'locked') {
            if (!$unlocked) {
                json_response([
                    'ok' => false,
                    'error' => 'Locked chats require PIN verification.',
                    'code' => 'LOCK_REQUIRED',
                    'locked_count' => Conversation::countLockedForUser($pdo, (int) $user['id']),
                ], 403);
            }
            $conversations = Conversation::listForUser($pdo, (int) $user['id'], true, true);
            json_response([
                'ok' => true,
                'scope' => 'locked',
                'conversations' => $conversations,
                'locked_count' => count($conversations),
                'is_lock_unlocked' => true,
            ]);
        }

        $conversations = Conversation::listForUser($pdo, (int) $user['id'], false, false);
        json_response([
            'ok' => true,
            'scope' => 'unlocked',
            'conversations' => $conversations,
            'locked_count' => Conversation::countLockedForUser($pdo, (int) $user['id']),
            'is_lock_unlocked' => $unlocked,
            'has_lock_pin' => ChatLockService::hasPinConfigured($pdo, (int) $user['id']),
        ]);
    }

    public static function start(array $user): void
    {
        $body = read_json_body();
        $pdo = Database::getConnection();

        $targetUserId = (int) ($body['user_id'] ?? 0);
        $targetCode = trim((string) ($body['user_code'] ?? ''));

        if ($targetUserId <= 0 && $targetCode !== '') {
            $found = User::findByCode($pdo, $targetCode);
            if (!$found) {
                json_response(['ok' => false, 'error' => 'No user found matching exact 5-character ID "' . $targetCode . '".'], 404);
            }
            $targetUserId = (int) $found['id'];
        }

        if ($targetUserId <= 0) {
            json_response(['ok' => false, 'error' => 'Provide a valid recipient user ID or 5-character code.'], 422);
        }

        try {
            $conv = Conversation::findOrCreateDirect($pdo, (int) $user['id'], $targetUserId);
            json_response(['ok' => true, 'conversation' => $conv]);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 400);
        }
    }

    public static function toggleMute(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $pdo = Database::getConnection();

        if (!Conversation::isMember($pdo, $convId, (int) $user['id'])) {
            json_response(['ok' => false, 'error' => 'Conversation not found.'], 404);
        }

        $pdo->prepare('UPDATE conversation_members SET is_muted = IF(is_muted = 1, 0, 1) WHERE conversation_id = :cid AND user_id = :uid')
            ->execute(['cid' => $convId, 'uid' => $user['id']]);

        $stmt = $pdo->prepare('SELECT is_muted FROM conversation_members WHERE conversation_id = :cid AND user_id = :uid LIMIT 1');
        $stmt->execute(['cid' => $convId, 'uid' => $user['id']]);

        json_response(['ok' => true, 'is_muted' => ((int) $stmt->fetchColumn()) === 1]);
    }

    public static function notifications(array $user): void
    {
        $pdo = Database::getConnection();
        json_response([
            'ok' => true,
            'notifications' => Notification::listForUser($pdo, (int) $user['id'], 25),
        ]);
    }

    public static function markNotificationsRead(array $user): void
    {
        $pdo = Database::getConnection();
        Notification::markAllRead($pdo, (int) $user['id']);
        json_response(['ok' => true]);
    }
}
