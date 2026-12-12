<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\Conversation;
use App\Models\Notification;
use App\Models\User;
use App\Services\ChatLockService;
use App\Services\UploadService;
use App\Services\WebSocketBridge;

final class GroupController
{
    public static function discover(array $user): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 30;

        $pdo = Database::getConnection();
        $groups = Conversation::discoverPublicGroups($pdo, (int) $user['id'], $q, $limit);

        json_response([
            'ok' => true,
            'query' => $q,
            'groups' => $groups,
        ]);
    }

    public static function create(array $user): void
    {
        $body = read_json_body();
        $name = (string) ($body['name'] ?? '');
        $description = (string) ($body['description'] ?? '');
        $isPublic = !array_key_exists('is_public', $body) || (bool) $body['is_public'];
        $memberIds = is_array($body['member_ids'] ?? null) ? $body['member_ids'] : [];

        $pdo = Database::getConnection();

        try {
            $created = Conversation::createGroup(
                $pdo,
                (int) $user['id'],
                $name,
                $description,
                $isPublic,
                $memberIds
            );
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        $conv = $created['conversation'];
        $convId = (int) $conv['id'];
        $addedIds = $created['added_member_ids'];

        if (!empty($addedIds)) {
            $groupName = (string) ($conv['group']['name'] ?? 'Group');
            foreach ($addedIds as $memberId) {
                Notification::create(
                    $pdo,
                    $memberId,
                    'group_added',
                    $groupName,
                    $user['display_name'] . ' added you to the group',
                    false,
                    'conversation',
                    $convId
                );
            }

            WebSocketBridge::publish($addedIds, [
                'type' => 'group_updated',
                'conversation_id' => $convId,
                'action' => 'added',
                'group_name' => $groupName,
                'actor_name' => $user['display_name'],
            ]);
        }

        json_response([
            'ok' => true,
            'conversation' => $conv,
            'added_count' => count($addedIds),
        ], 201);
    }

    public static function join(array $user): void
    {
        $body = read_json_body();
        $convId = !empty($body['conversation_id']) ? (int) $body['conversation_id'] : null;
        $inviteCode = isset($body['invite_code']) ? (string) $body['invite_code'] : null;

        $pdo = Database::getConnection();

        try {
            $result = Conversation::joinGroup($pdo, (int) $user['id'], $convId, $inviteCode);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 400);
        }

        $conv = $result['conversation'];
        $joinedConvId = (int) $conv['id'];

        if (!$result['already_member']) {
            $otherIds = Conversation::getOtherMemberIds($pdo, $joinedConvId, (int) $user['id']);
            if (!empty($otherIds)) {
                if (!empty($result['system_message'])) {
                    WebSocketBridge::publish($otherIds, [
                        'type' => 'new_message',
                        'conversation_id' => $joinedConvId,
                        'message' => $result['system_message'],
                        'is_locked_for_recipient' => false,
                    ]);
                }
                WebSocketBridge::publish($otherIds, [
                    'type' => 'group_updated',
                    'conversation_id' => $joinedConvId,
                    'action' => 'member_joined',
                    'user_id' => (int) $user['id'],
                    'actor_name' => $user['display_name'],
                ]);
            }
        }

        json_response([
            'ok' => true,
            'already_member' => $result['already_member'],
            'conversation' => $conv,
        ]);
    }

    public static function details(array $user): void
    {
        $convId = (int) ($_GET['conversation_id'] ?? 0);
        $pdo = Database::getConnection();

        if ($convId <= 0 || !Conversation::isMember($pdo, $convId, (int) $user['id'])) {
            json_response(['ok' => false, 'error' => 'Group not found.'], 404);
        }
        if (Conversation::isLockedForUser($pdo, $convId, (int) $user['id']) && !ChatLockService::isUnlockedInSession()) {
            json_response(['ok' => false, 'error' => 'This group is locked. Unlock your vault first.', 'code' => 'LOCK_REQUIRED'], 403);
        }

        $details = Conversation::getGroupDetailsForUser($pdo, $convId, (int) $user['id']);
        if (!$details) {
            json_response(['ok' => false, 'error' => 'Group not found.'], 404);
        }

        json_response([
            'ok' => true,
            'conversation' => $details,
            'members' => $details['members'],
        ]);
    }

    public static function update(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $pdo = Database::getConnection();

        $fields = [];
        if (array_key_exists('name', $body)) {
            $fields['name'] = $body['name'];
        }
        if (array_key_exists('description', $body)) {
            $fields['description'] = $body['description'];
        }
        if (array_key_exists('is_public', $body)) {
            $fields['is_public'] = (bool) $body['is_public'];
        }

        try {
            $updated = Conversation::updateGroup($pdo, $convId, (int) $user['id'], $fields);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        $members = Conversation::getMemberIds($pdo, $convId);
        WebSocketBridge::publish($members, [
            'type' => 'group_updated',
            'conversation_id' => $convId,
            'action' => 'details_updated',
        ]);

        json_response([
            'ok' => true,
            'conversation' => $updated,
            'members' => $updated['members'],
        ]);
    }

    public static function uploadAvatar(array $user): void
    {
        $convId = (int) ($_POST['conversation_id'] ?? 0);
        if (empty($_FILES['avatar'])) {
            json_response(['ok' => false, 'error' => 'No group image uploaded.'], 400);
        }

        $pdo = Database::getConnection();
        $raw = Conversation::findRawById($pdo, $convId);
        if (!$raw || $raw['type'] !== 'group') {
            json_response(['ok' => false, 'error' => 'Group not found.'], 404);
        }

        $role = Conversation::getMemberRole($pdo, $convId, (int) $user['id']);
        if (!in_array($role, ['owner', 'admin'], true)) {
            json_response(['ok' => false, 'error' => 'Only group owners and admins can change the group photo.'], 403);
        }

        try {
            $saved = UploadService::saveAvatar($_FILES['avatar']);
            if (!empty($raw['group_avatar_path'])) {
                UploadService::deleteStoredFile((string) $raw['group_avatar_path']);
            }
            $pdo->prepare('UPDATE conversations SET group_avatar_path = :path WHERE id = :cid')
                ->execute(['path' => $saved['storage_path'], 'cid' => $convId]);

            $details = Conversation::getGroupDetailsForUser($pdo, $convId, (int) $user['id']);
            $members = Conversation::getMemberIds($pdo, $convId);
            WebSocketBridge::publish($members, [
                'type' => 'group_updated',
                'conversation_id' => $convId,
                'action' => 'avatar_updated',
            ]);

            json_response(['ok' => true, 'conversation' => $details]);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public static function removeAvatar(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $pdo = Database::getConnection();

        $raw = Conversation::findRawById($pdo, $convId);
        if (!$raw || $raw['type'] !== 'group') {
            json_response(['ok' => false, 'error' => 'Group not found.'], 404);
        }

        $role = Conversation::getMemberRole($pdo, $convId, (int) $user['id']);
        if (!in_array($role, ['owner', 'admin'], true)) {
            json_response(['ok' => false, 'error' => 'Only group owners and admins can change the group photo.'], 403);
        }

        if (!empty($raw['group_avatar_path'])) {
            UploadService::deleteStoredFile((string) $raw['group_avatar_path']);
        }
        $pdo->prepare('UPDATE conversations SET group_avatar_path = NULL WHERE id = :cid')
            ->execute(['cid' => $convId]);

        $details = Conversation::getGroupDetailsForUser($pdo, $convId, (int) $user['id']);
        $members = Conversation::getMemberIds($pdo, $convId);
        WebSocketBridge::publish($members, [
            'type' => 'group_updated',
            'conversation_id' => $convId,
            'action' => 'avatar_updated',
        ]);

        json_response(['ok' => true, 'conversation' => $details]);
    }

    public static function regenerateInvite(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $pdo = Database::getConnection();

        try {
            $newCode = Conversation::regenerateInviteCode($pdo, $convId, (int) $user['id']);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 403);
        }

        $members = Conversation::getMemberIds($pdo, $convId);
        WebSocketBridge::publish($members, [
            'type' => 'group_updated',
            'conversation_id' => $convId,
            'action' => 'invite_regenerated',
        ]);

        json_response(['ok' => true, 'invite_code' => $newCode]);
    }

    public static function addMember(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $targetUserId = (int) ($body['user_id'] ?? 0);
        $targetCode = trim((string) ($body['user_code'] ?? ''));

        $pdo = Database::getConnection();
        if ($targetUserId <= 0 && $targetCode !== '') {
            $found = User::findByCode($pdo, $targetCode);
            if (!$found) {
                json_response(['ok' => false, 'error' => 'No active user found with exact 5-character ID "' . $targetCode . '".'], 404);
            }
            $targetUserId = (int) $found['id'];
        }

        if ($convId <= 0 || $targetUserId <= 0) {
            json_response(['ok' => false, 'error' => 'Provide a valid group and user to add.'], 422);
        }

        try {
            $result = Conversation::addMember($pdo, $convId, (int) $user['id'], $targetUserId);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 400);
        }

        $groupName = (string) ($result['group']['group']['name'] ?? 'Group');
        Notification::create(
            $pdo,
            $targetUserId,
            'group_added',
            $groupName,
            $user['display_name'] . ' added you to the group',
            false,
            'conversation',
            $convId
        );

        $memberIds = Conversation::getMemberIds($pdo, $convId);
        if (!empty($result['system_message'])) {
            WebSocketBridge::publish($memberIds, [
                'type' => 'new_message',
                'conversation_id' => $convId,
                'message' => $result['system_message'],
                'is_locked_for_recipient' => false,
            ]);
        }
        WebSocketBridge::publish($memberIds, [
            'type' => 'group_updated',
            'conversation_id' => $convId,
            'action' => 'member_added',
            'group_name' => $groupName,
            'actor_name' => $user['display_name'],
        ]);

        json_response([
            'ok' => true,
            'conversation' => $result['group'],
            'members' => $result['group']['members'],
        ]);
    }

    public static function removeMember(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $targetUserId = (int) ($body['user_id'] ?? 0);

        $pdo = Database::getConnection();
        try {
            $result = Conversation::removeMember($pdo, $convId, (int) $user['id'], $targetUserId);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 403);
        }

        $remainingIds = Conversation::getMemberIds($pdo, $convId);
        if (!empty($result['system_message'])) {
            WebSocketBridge::publish($remainingIds, [
                'type' => 'new_message',
                'conversation_id' => $convId,
                'message' => $result['system_message'],
                'is_locked_for_recipient' => false,
            ]);
        }
        WebSocketBridge::publish($remainingIds, [
            'type' => 'group_updated',
            'conversation_id' => $convId,
            'action' => 'member_removed',
        ]);
        WebSocketBridge::publish([$targetUserId], [
            'type' => 'group_removed',
            'conversation_id' => $convId,
            'reason' => 'You were removed from the group.',
        ]);

        json_response([
            'ok' => true,
            'conversation' => $result['group'],
            'members' => $result['group']['members'],
        ]);
    }

    public static function setMemberRole(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $targetUserId = (int) ($body['user_id'] ?? 0);
        $role = (string) ($body['role'] ?? '');

        $pdo = Database::getConnection();
        try {
            $result = Conversation::setMemberRole($pdo, $convId, (int) $user['id'], $targetUserId, $role);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 403);
        }

        $memberIds = Conversation::getMemberIds($pdo, $convId);
        if (!empty($result['system_message'])) {
            WebSocketBridge::publish($memberIds, [
                'type' => 'new_message',
                'conversation_id' => $convId,
                'message' => $result['system_message'],
                'is_locked_for_recipient' => false,
            ]);
        }
        WebSocketBridge::publish($memberIds, [
            'type' => 'group_updated',
            'conversation_id' => $convId,
            'action' => 'role_updated',
        ]);

        json_response([
            'ok' => true,
            'conversation' => $result['group'],
            'members' => $result['group']['members'],
        ]);
    }

    public static function leave(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $pdo = Database::getConnection();

        try {
            $result = Conversation::leaveGroup($pdo, $convId, (int) $user['id']);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 400);
        }

        if (!$result['deleted'] && !empty($result['remaining_member_ids'])) {
            if (!empty($result['system_message'])) {
                WebSocketBridge::publish($result['remaining_member_ids'], [
                    'type' => 'new_message',
                    'conversation_id' => $convId,
                    'message' => $result['system_message'],
                    'is_locked_for_recipient' => false,
                ]);
            }
            WebSocketBridge::publish($result['remaining_member_ids'], [
                'type' => 'group_updated',
                'conversation_id' => $convId,
                'action' => 'member_left',
            ]);
        }

        json_response(['ok' => true, 'deleted' => $result['deleted']]);
    }

    public static function delete(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $pdo = Database::getConnection();

        try {
            $result = Conversation::deleteGroup($pdo, $convId, (int) $user['id']);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 403);
        }

        $otherMembers = array_values(array_filter(
            $result['member_ids'],
            static fn (int $uid): bool => $uid !== (int) $user['id']
        ));
        if (!empty($otherMembers)) {
            WebSocketBridge::publish($otherMembers, [
                'type' => 'group_removed',
                'conversation_id' => $convId,
                'reason' => 'The group "' . $result['group_name'] . '" was deleted by its owner.',
            ]);
        }

        json_response(['ok' => true, 'deleted' => true]);
    }
}
