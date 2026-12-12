<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\Conversation;
use App\Services\ChatLockService;

final class LockController
{
    public static function status(array $user): void
    {
        $pdo = Database::getConnection();
        json_response([
            'ok' => true,
            'has_pin' => ChatLockService::hasPinConfigured($pdo, (int) $user['id']),
            'is_unlocked' => ChatLockService::isUnlockedInSession(),
            'locked_count' => Conversation::countLockedForUser($pdo, (int) $user['id']),
            'google_recovery_ready' => ((int) ($_SESSION['chat_lock_recovery_verified_until'] ?? 0)) > time(),
        ]);
    }

    public static function setupPin(array $user): void
    {
        $body = read_json_body();
        $pin = (string) ($body['pin'] ?? '');
        $currentPin = isset($body['current_pin']) ? (string) $body['current_pin'] : null;

        try {
            $pdo = Database::getConnection();
            $recoveryCode = ChatLockService::setupPin($pdo, (int) $user['id'], $pin, $currentPin);
            json_response([
                'ok' => true,
                'recovery_code' => $recoveryCode,
                'message' => 'Chat Lock PIN configured. Save your recovery code in a safe place.',
            ]);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function unlock(array $user): void
    {
        $body = read_json_body();
        $pin = (string) ($body['pin'] ?? '');

        try {
            $pdo = Database::getConnection();
            ChatLockService::verifyAndUnlock($pdo, (int) $user['id'], $pin);
            json_response(['ok' => true, 'is_unlocked' => true]);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 403);
        }
    }

    public static function relock(): void
    {
        ChatLockService::relockSession();
        json_response(['ok' => true, 'is_unlocked' => false]);
    }

    public static function recoverPin(array $user): void
    {
        $body = read_json_body();
        $newPin = (string) ($body['new_pin'] ?? '');
        $recoveryCode = isset($body['recovery_code']) ? (string) $body['recovery_code'] : null;

        try {
            $pdo = Database::getConnection();
            $nextRecovery = ChatLockService::recoverAndResetPin($pdo, (int) $user['id'], $newPin, $recoveryCode);
            json_response([
                'ok' => true,
                'recovery_code' => $nextRecovery,
                'message' => 'Chat Lock PIN reset successfully. Save your new recovery code.',
            ]);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 403);
        }
    }

    public static function lockConversation(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $pdo = Database::getConnection();

        if (!Conversation::isMember($pdo, $convId, (int) $user['id'])) {
            json_response(['ok' => false, 'error' => 'Conversation not found.'], 404);
        }
        if (!ChatLockService::hasPinConfigured($pdo, (int) $user['id'])) {
            json_response(['ok' => false, 'error' => 'Please set up a Chat Lock PIN first.', 'code' => 'PIN_NOT_SET'], 422);
        }

        $pdo->prepare('INSERT IGNORE INTO locked_chats (user_id, conversation_id) VALUES (:uid, :cid)')
            ->execute(['uid' => $user['id'], 'cid' => $convId]);

        json_response(['ok' => true, 'conversation_id' => $convId, 'is_locked' => true]);
    }

    public static function unlockConversation(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $pdo = Database::getConnection();

        if (!Conversation::isMember($pdo, $convId, (int) $user['id'])) {
            json_response(['ok' => false, 'error' => 'Conversation not found.'], 404);
        }
        if (!ChatLockService::isUnlockedInSession()) {
            json_response(['ok' => false, 'error' => 'Unlock Locked Chats with your PIN before removing a chat lock.', 'code' => 'LOCK_REQUIRED'], 403);
        }

        $pdo->prepare('DELETE FROM locked_chats WHERE user_id = :uid AND conversation_id = :cid')
            ->execute(['uid' => $user['id'], 'cid' => $convId]);

        json_response(['ok' => true, 'conversation_id' => $convId, 'is_locked' => false]);
    }
}
