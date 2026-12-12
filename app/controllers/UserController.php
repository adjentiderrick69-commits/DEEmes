<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\Conversation;
use App\Models\User;
use App\Services\SecurityService;
use App\Services\UserCodeService;
use App\Services\WebSocketBridge;

final class UserController
{
    public static function search(array $user): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q === '') {
            json_response(['ok' => true, 'users' => []]);
        }

        $pdo = Database::getConnection();
        $users = User::search($pdo, $q, (int) $user['id'], 15);
        json_response([
            'ok' => true,
            'query' => $q,
            'is_code_query' => UserCodeService::isValidFormat($q),
            'users' => $users,
        ]);
    }

    public static function findByCode(array $user): void
    {
        $code = trim((string) ($_GET['code'] ?? ''));
        if (!UserCodeService::isValidFormat($code)) {
            json_response(['ok' => false, 'error' => 'User ID must be exactly 5 case-sensitive alphanumeric characters (e.g., A7kP2).'], 422);
        }

        $pdo = Database::getConnection();
        $found = User::findByCode($pdo, $code);
        if (!$found || (int) $found['id'] === (int) $user['id']) {
            json_response(['ok' => false, 'error' => 'No active user found with that exact case-sensitive ID.'], 404);
        }

        $block = Conversation::isBlockedBetween($pdo, (int) $user['id'], (int) $found['id']);
        if ($block['blocked_by_other']) {
            json_response(['ok' => false, 'error' => 'User is unavailable.'], 404);
        }

        json_response([
            'ok' => true,
            'user' => User::toPublicArray($found, false),
        ]);
    }

    public static function profile(array $user): void
    {
        $targetId = (int) ($_GET['user_id'] ?? 0);
        if ($targetId <= 0) {
            json_response(['ok' => false, 'error' => 'Invalid user ID.'], 400);
        }
        $pdo = Database::getConnection();
        $target = User::findById($pdo, $targetId);
        if (!$target || $target['status'] !== 'active') {
            json_response(['ok' => false, 'error' => 'User not found.'], 404);
        }
        $block = Conversation::isBlockedBetween($pdo, (int) $user['id'], $targetId);
        json_response([
            'ok' => true,
            'user' => User::toPublicArray($target, false),
            'blocked_by_me' => $block['blocked_by_me'],
            'blocked_by_other' => $block['blocked_by_other'],
        ]);
    }

    public static function blockUser(array $user): void
    {
        $body = read_json_body();
        $targetId = (int) ($body['user_id'] ?? 0);
        $reason = SecurityService::sanitizePlainText((string) ($body['reason'] ?? ''), 255);

        if ($targetId <= 0 || $targetId === (int) $user['id']) {
            json_response(['ok' => false, 'error' => 'Invalid target user.'], 400);
        }

        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO blocked_users (blocker_id, blocked_id, reason) VALUES (:b1, :b2, :r)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason)'
        )->execute(['b1' => $user['id'], 'b2' => $targetId, 'r' => $reason ?: null]);

        WebSocketBridge::publish([$targetId, (int) $user['id']], [
            'type' => 'block_updated',
            'blocker_id' => (int) $user['id'],
            'blocked_id' => $targetId,
            'blocked' => true,
        ]);

        json_response(['ok' => true, 'blocked' => true]);
    }

    public static function unblockUser(array $user): void
    {
        $body = read_json_body();
        $targetId = (int) ($body['user_id'] ?? 0);
        if ($targetId <= 0) {
            json_response(['ok' => false, 'error' => 'Invalid target user.'], 400);
        }

        $pdo = Database::getConnection();
        $pdo->prepare('DELETE FROM blocked_users WHERE blocker_id = :b1 AND blocked_id = :b2')
            ->execute(['b1' => $user['id'], 'b2' => $targetId]);

        WebSocketBridge::publish([$targetId, (int) $user['id']], [
            'type' => 'block_updated',
            'blocker_id' => (int) $user['id'],
            'blocked_id' => $targetId,
            'blocked' => false,
        ]);

        json_response(['ok' => true, 'blocked' => false]);
    }
}
