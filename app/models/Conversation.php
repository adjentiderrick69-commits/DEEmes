<?php
declare(strict_types=1);

namespace App\Models;

use App\Services\SecurityService;
use App\Services\UploadService;
use PDO;
use RuntimeException;

final class Conversation
{
    private const INVITE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function directPairKey(int $userA, int $userB): string
    {
        $min = min($userA, $userB);
        $max = max($userA, $userB);
        return "{$min}:{$max}";
    }

    public static function findRawById(PDO $pdo, int $conversationId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM conversations WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $conversationId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function getType(PDO $pdo, int $conversationId): ?string
    {
        $stmt = $pdo->prepare('SELECT type FROM conversations WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $conversationId]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (string) $val : null;
    }

    public static function findOrCreateDirect(PDO $pdo, int $userA, int $userB): array
    {
        if ($userA === $userB) {
            throw new RuntimeException('You cannot start a conversation with yourself.');
        }

        // Verify target user exists and is active
        $target = User::findById($pdo, $userB);
        if (!$target || $target['status'] !== 'active') {
            throw new RuntimeException('Recipient account not found or unavailable.');
        }

        $pairKey = self::directPairKey($userA, $userB);
        $stmt = $pdo->prepare('SELECT id FROM conversations WHERE direct_pair_key = :pk LIMIT 1');
        $stmt->execute(['pk' => $pairKey]);
        $existing = $stmt->fetch();

        if ($existing) {
            $convId = (int) $existing['id'];
        } else {
            $pdo->beginTransaction();
            try {
                $ins = $pdo->prepare('INSERT INTO conversations (type, direct_pair_key) VALUES ("private", :pk)');
                $ins->execute(['pk' => $pairKey]);
                $convId = (int) $pdo->lastInsertId();

                $insMember = $pdo->prepare(
                    'INSERT INTO conversation_members (conversation_id, user_id, role) VALUES (:cid, :uid, "member")'
                );
                $insMember->execute(['cid' => $convId, 'uid' => $userA]);
                $insMember->execute(['cid' => $convId, 'uid' => $userB]);

                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                // Handle rare race condition on unique pair key
                $stmt->execute(['pk' => $pairKey]);
                $retry = $stmt->fetch();
                if ($retry) {
                    $convId = (int) $retry['id'];
                } else {
                    throw $e;
                }
            }
        }

        return self::getForUser($pdo, $convId, $userA) ?? throw new RuntimeException('Failed to load conversation.');
    }

    public static function isMember(PDO $pdo, int $conversationId, int $userId): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM conversation_members WHERE conversation_id = :cid AND user_id = :uid LIMIT 1');
        $stmt->execute(['cid' => $conversationId, 'uid' => $userId]);
        return $stmt->fetchColumn() !== false;
    }

    public static function getMemberRole(PDO $pdo, int $conversationId, int $userId): ?string
    {
        $stmt = $pdo->prepare('SELECT role FROM conversation_members WHERE conversation_id = :cid AND user_id = :uid LIMIT 1');
        $stmt->execute(['cid' => $conversationId, 'uid' => $userId]);
        $role = $stmt->fetchColumn();
        return $role !== false ? (string) $role : null;
    }

    public static function getMemberIds(PDO $pdo, int $conversationId): array
    {
        $stmt = $pdo->prepare('SELECT user_id FROM conversation_members WHERE conversation_id = :cid');
        $stmt->execute(['cid' => $conversationId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public static function getOtherMemberIds(PDO $pdo, int $conversationId, int $userId): array
    {
        $stmt = $pdo->prepare('SELECT user_id FROM conversation_members WHERE conversation_id = :cid AND user_id != :uid');
        $stmt->execute(['cid' => $conversationId, 'uid' => $userId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public static function getOtherMemberId(PDO $pdo, int $conversationId, int $userId): ?int
    {
        $stmt = $pdo->prepare('SELECT user_id FROM conversation_members WHERE conversation_id = :cid AND user_id != :uid LIMIT 1');
        $stmt->execute(['cid' => $conversationId, 'uid' => $userId]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (int) $val : null;
    }

    public static function isLockedForUser(PDO $pdo, int $conversationId, int $userId): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM locked_chats WHERE user_id = :uid AND conversation_id = :cid LIMIT 1');
        $stmt->execute(['uid' => $userId, 'cid' => $conversationId]);
        return $stmt->fetchColumn() !== false;
    }

    public static function isBlockedBetween(PDO $pdo, int $userA, int $userB): array
    {
        $stmt = $pdo->prepare(
            'SELECT blocker_id, blocked_id FROM blocked_users
             WHERE (blocker_id = :a1 AND blocked_id = :b1) OR (blocker_id = :b2 AND blocked_id = :a2)'
        );
        $stmt->execute(['a1' => $userA, 'b1' => $userB, 'b2' => $userB, 'a2' => $userA]);
        $rows = $stmt->fetchAll() ?: [];
        $blockedByMe = false;
        $blockedByOther = false;
        foreach ($rows as $row) {
            if ((int) $row['blocker_id'] === $userA) {
                $blockedByMe = true;
            }
            if ((int) $row['blocker_id'] === $userB) {
                $blockedByOther = true;
            }
        }
        return [
            'blocked_by_me' => $blockedByMe,
            'blocked_by_other' => $blockedByOther,
            'any_blocked' => $blockedByMe || $blockedByOther,
        ];
    }

    public static function resolveGroupAvatarUrl(array $convRow): ?string
    {
        if (!empty($convRow['group_avatar_path'])) {
            $id = (int) ($convRow['conversation_id'] ?? $convRow['id'] ?? 0);
            return app_url('api/media.php?type=group_avatar&conversation_id=' . $id . '&v=' . substr(md5((string) $convRow['group_avatar_path']), 0, 8));
        }
        return null;
    }

    public static function generateUniqueInviteCode(PDO $pdo, int $length = 8): string
    {
        $alphabetLen = strlen(self::INVITE_ALPHABET);
        $stmt = $pdo->prepare('SELECT 1 FROM conversations WHERE invite_code = :code LIMIT 1');

        for ($attempt = 0; $attempt < 30; $attempt++) {
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= self::INVITE_ALPHABET[random_int(0, $alphabetLen - 1)];
            }
            $stmt->execute(['code' => $code]);
            if ($stmt->fetchColumn() === false) {
                return $code;
            }
        }

        throw new RuntimeException('Unable to generate a unique group invite code. Please try again.');
    }

    public static function normalizeInviteCode(string $raw): string
    {
        $trimmed = trim($raw);
        // Support full invite URLs like https://.../index.php?join_group=ABCD1234
        if (str_contains($trimmed, 'join_group=')) {
            $parsed = parse_url($trimmed, PHP_URL_QUERY);
            if (is_string($parsed)) {
                parse_str($parsed, $qs);
                if (!empty($qs['join_group'])) {
                    $trimmed = (string) $qs['join_group'];
                }
            }
        }
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $trimmed) ?? '');
    }

    public static function createGroup(
        PDO $pdo,
        int $creatorId,
        string $name,
        string $description = '',
        bool $isPublic = true,
        array $initialMemberIds = []
    ): array {
        $cleanName = SecurityService::sanitizePlainText($name, 100);
        if (mb_strlen($cleanName) < 2) {
            throw new RuntimeException('Group name must be at least 2 characters long.');
        }
        $cleanDesc = SecurityService::sanitizePlainText($description, 300);

        $creator = User::findById($pdo, $creatorId);
        if (!$creator || $creator['status'] !== 'active') {
            throw new RuntimeException('Creator account is unavailable.');
        }

        // Filter and validate initial member IDs
        $candidateIds = array_values(array_unique(array_filter(
            array_map('intval', $initialMemberIds),
            static fn (int $uid): bool => $uid > 0 && $uid !== $creatorId
        )));
        $candidateIds = array_slice($candidateIds, 0, 50);

        $validMemberIds = [];
        if (!empty($candidateIds)) {
            $ph = implode(',', array_fill(0, count($candidateIds), '?'));
            $stmt = $pdo->prepare(
                "SELECT id FROM users
                 WHERE id IN ({$ph})
                   AND status = 'active'
                   AND id NOT IN (SELECT blocker_id FROM blocked_users WHERE blocked_id = ?)"
            );
            $stmt->execute([...$candidateIds, $creatorId]);
            $validMemberIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        }

        $inviteCode = self::generateUniqueInviteCode($pdo);

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO conversations (type, direct_pair_key, name, description, invite_code, is_public, created_by)
                 VALUES ("group", NULL, :name, :desc, :code, :pub, :creator)'
            );
            $ins->execute([
                'name' => $cleanName,
                'desc' => $cleanDesc !== '' ? $cleanDesc : null,
                'code' => $inviteCode,
                'pub' => $isPublic ? 1 : 0,
                'creator' => $creatorId,
            ]);
            $convId = (int) $pdo->lastInsertId();

            $insMember = $pdo->prepare(
                'INSERT INTO conversation_members (conversation_id, user_id, role) VALUES (:cid, :uid, :role)'
            );
            $insMember->execute(['cid' => $convId, 'uid' => $creatorId, 'role' => 'owner']);
            foreach ($validMemberIds as $uid) {
                $insMember->execute(['cid' => $convId, 'uid' => $uid, 'role' => 'member']);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $sysMsg = Message::create(
            $pdo,
            $convId,
            $creatorId,
            'system',
            $creator['display_name'] . ' created the group "' . $cleanName . '"'
        );

        $conv = self::getForUser($pdo, $convId, $creatorId);
        if (!$conv) {
            throw new RuntimeException('Failed to load created group.');
        }

        return [
            'conversation' => $conv,
            'added_member_ids' => $validMemberIds,
            'system_message' => $sysMsg,
        ];
    }

    public static function discoverPublicGroups(PDO $pdo, int $userId, string $query = '', int $limit = 30): array
    {
        $query = trim($query);
        $limit = max(1, min(60, $limit));
        $normalizedCode = self::normalizeInviteCode($query);
        $hasCodeQuery = strlen($normalizedCode) >= 6 && strlen($normalizedCode) <= 16;

        $where = ['c.type = "group"'];
        $params = ['me' => $userId];

        if ($query !== '') {
            if ($hasCodeQuery) {
                $where[] = '((c.is_public = 1 AND (c.name LIKE :like1 OR c.description LIKE :like2)) OR UPPER(c.invite_code) = :exactCode)';
                $params['like1'] = '%' . $query . '%';
                $params['like2'] = '%' . $query . '%';
                $params['exactCode'] = $normalizedCode;
            } else {
                $where[] = 'c.is_public = 1 AND (c.name LIKE :like1 OR c.description LIKE :like2)';
                $params['like1'] = '%' . $query . '%';
                $params['like2'] = '%' . $query . '%';
            }
        } else {
            $where[] = 'c.is_public = 1';
        }

        $whereSql = implode(' AND ', $where);
        $exactOrder = $hasCodeQuery ? '(UPPER(c.invite_code) = :exactCodeOrder) DESC, ' : '';
        if ($hasCodeQuery) {
            $params['exactCodeOrder'] = $normalizedCode;
        }

        $sql = "
            SELECT
                c.id,
                c.name,
                c.description,
                c.group_avatar_path,
                c.invite_code,
                c.is_public,
                c.created_at,
                c.last_message_at,
                (SELECT COUNT(*) FROM conversation_members cm WHERE cm.conversation_id = c.id) AS member_count,
                (SELECT COUNT(*) FROM conversation_members cm INNER JOIN users u ON u.id = cm.user_id WHERE cm.conversation_id = c.id AND u.is_online = 1) AS online_count,
                EXISTS (SELECT 1 FROM conversation_members cm2 WHERE cm2.conversation_id = c.id AND cm2.user_id = :me) AS is_member
            FROM conversations c
            WHERE {$whereSql}
            ORDER BY {$exactOrder} is_member ASC, member_count DESC, COALESCE(c.last_message_at, c.created_at) DESC
            LIMIT {$limit}
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        $groups = [];
        foreach ($rows as $r) {
            $isMember = (bool) $r['is_member'];
            $isPublic = (bool) $r['is_public'];
            $exactCodeMatch = $hasCodeQuery && strtoupper((string) ($r['invite_code'] ?? '')) === $normalizedCode;
            $groups[] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'description' => (string) ($r['description'] ?? ''),
                'is_public' => $isPublic,
                'invite_code' => ($isPublic || $isMember || $exactCodeMatch) ? (string) $r['invite_code'] : null,
                'avatar_url' => self::resolveGroupAvatarUrl($r),
                'member_count' => (int) $r['member_count'],
                'online_count' => (int) $r['online_count'],
                'is_member' => $isMember,
                'exact_code_match' => $exactCodeMatch,
                'created_at' => $r['created_at'],
            ];
        }

        return $groups;
    }

    public static function joinGroup(PDO $pdo, int $userId, ?int $conversationId = null, ?string $inviteCode = null): array
    {
        $group = null;
        if ($inviteCode !== null && trim($inviteCode) !== '') {
            $code = self::normalizeInviteCode($inviteCode);
            if ($code === '') {
                throw new RuntimeException('Please enter a valid group invite code.');
            }
            $stmt = $pdo->prepare('SELECT * FROM conversations WHERE type = "group" AND UPPER(invite_code) = :code LIMIT 1');
            $stmt->execute(['code' => $code]);
            $group = $stmt->fetch() ?: null;
            if (!$group) {
                throw new RuntimeException('No group found with invite code "' . $code . '".');
            }
        } elseif ($conversationId !== null && $conversationId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM conversations WHERE id = :id AND type = "group" LIMIT 1');
            $stmt->execute(['id' => $conversationId]);
            $group = $stmt->fetch() ?: null;
            if (!$group) {
                throw new RuntimeException('Group not found.');
            }
            if ((int) $group['is_public'] !== 1 && !self::isMember($pdo, (int) $group['id'], $userId)) {
                throw new RuntimeException('This group is private. You need an invite code to join.');
            }
        } else {
            throw new RuntimeException('Provide a public group or an invite code to join.');
        }

        $convId = (int) $group['id'];
        if (self::isMember($pdo, $convId, $userId)) {
            $conv = self::getForUser($pdo, $convId, $userId);
            return [
                'conversation' => $conv,
                'already_member' => true,
                'system_message' => null,
            ];
        }

        $user = User::findById($pdo, $userId);
        if (!$user || $user['status'] !== 'active') {
            throw new RuntimeException('Your account cannot join groups right now.');
        }

        $pdo->prepare(
            'INSERT IGNORE INTO conversation_members (conversation_id, user_id, role) VALUES (:cid, :uid, "member")'
        )->execute(['cid' => $convId, 'uid' => $userId]);

        $sysMsg = Message::create(
            $pdo,
            $convId,
            $userId,
            'system',
            $user['display_name'] . ' joined the group'
        );

        // Clear unread count for the user who just joined
        $pdo->prepare('UPDATE conversation_members SET unread_count = 0 WHERE conversation_id = :cid AND user_id = :uid')
            ->execute(['cid' => $convId, 'uid' => $userId]);

        return [
            'conversation' => self::getForUser($pdo, $convId, $userId),
            'already_member' => false,
            'system_message' => $sysMsg,
        ];
    }

    public static function getMembersDetailed(PDO $pdo, int $conversationId): array
    {
        $stmt = $pdo->prepare(
            "SELECT
                cm.user_id,
                cm.role,
                cm.joined_at,
                u.user_code,
                u.display_name,
                u.is_online,
                u.last_seen_at,
                u.status,
                p.avatar_path,
                p.google_avatar_url,
                p.bio,
                p.status_message,
                p.show_last_seen
             FROM conversation_members cm
             INNER JOIN users u ON u.id = cm.user_id
             INNER JOIN user_profiles p ON p.user_id = u.id
             WHERE cm.conversation_id = :cid
             ORDER BY FIELD(cm.role, 'owner', 'admin', 'member'), u.is_online DESC, u.display_name ASC"
        );
        $stmt->execute(['cid' => $conversationId]);
        $rows = $stmt->fetchAll() ?: [];

        $ids = array_column($rows, 'user_id');
        $badgesMap = Badge::getForUsers($pdo, $ids);

        $members = [];
        foreach ($rows as $row) {
            $uid = (int) $row['user_id'];
            $members[] = [
                'id' => $uid,
                'user_code' => $row['user_code'],
                'display_name' => $row['display_name'],
                'role' => $row['role'],
                'joined_at' => $row['joined_at'],
                'is_online' => (bool) $row['is_online'],
                'last_seen_at' => (int) $row['show_last_seen'] === 1 ? $row['last_seen_at'] : null,
                'bio' => $row['bio'],
                'status_message' => $row['status_message'],
                'avatar_url' => User::resolveAvatarUrl([
                    'id' => $uid,
                    'avatar_path' => $row['avatar_path'],
                    'google_avatar_url' => $row['google_avatar_url'],
                ]),
                'badges' => $badgesMap[$uid] ?? [],
            ];
        }

        return $members;
    }

    public static function getGroupDetailsForUser(PDO $pdo, int $conversationId, int $userId): ?array
    {
        $conv = self::getForUser($pdo, $conversationId, $userId);
        if (!$conv || $conv['type'] !== 'group') {
            return null;
        }
        $conv['members'] = self::getMembersDetailed($pdo, $conversationId);
        return $conv;
    }

    public static function updateGroup(PDO $pdo, int $conversationId, int $actorId, array $fields): array
    {
        $raw = self::findRawById($pdo, $conversationId);
        if (!$raw || $raw['type'] !== 'group') {
            throw new RuntimeException('Group not found.');
        }

        $role = self::getMemberRole($pdo, $conversationId, $actorId);
        if (!in_array($role, ['owner', 'admin'], true)) {
            throw new RuntimeException('Only group owners and admins can edit group details.');
        }

        $updates = [];
        $params = ['cid' => $conversationId];

        if (array_key_exists('name', $fields)) {
            $name = SecurityService::sanitizePlainText((string) $fields['name'], 100);
            if (mb_strlen($name) < 2) {
                throw new RuntimeException('Group name must be at least 2 characters long.');
            }
            $updates[] = 'name = :name';
            $params['name'] = $name;
        }

        if (array_key_exists('description', $fields)) {
            $desc = SecurityService::sanitizePlainText((string) $fields['description'], 300);
            $updates[] = 'description = :desc';
            $params['desc'] = $desc !== '' ? $desc : null;
        }

        if (array_key_exists('is_public', $fields)) {
            $updates[] = 'is_public = :pub';
            $params['pub'] = !empty($fields['is_public']) ? 1 : 0;
        }

        if (empty($updates)) {
            throw new RuntimeException('No changes provided.');
        }

        $pdo->prepare('UPDATE conversations SET ' . implode(', ', $updates) . ' WHERE id = :cid')
            ->execute($params);

        return self::getGroupDetailsForUser($pdo, $conversationId, $actorId)
            ?? throw new RuntimeException('Failed to reload group details.');
    }

    public static function regenerateInviteCode(PDO $pdo, int $conversationId, int $actorId): string
    {
        $raw = self::findRawById($pdo, $conversationId);
        if (!$raw || $raw['type'] !== 'group') {
            throw new RuntimeException('Group not found.');
        }
        $role = self::getMemberRole($pdo, $conversationId, $actorId);
        if (!in_array($role, ['owner', 'admin'], true)) {
            throw new RuntimeException('Only group owners and admins can regenerate the invite code.');
        }

        $newCode = self::generateUniqueInviteCode($pdo);
        $pdo->prepare('UPDATE conversations SET invite_code = :code WHERE id = :cid')
            ->execute(['code' => $newCode, 'cid' => $conversationId]);
        return $newCode;
    }

    public static function addMember(PDO $pdo, int $conversationId, int $actorId, int $targetUserId): array
    {
        $raw = self::findRawById($pdo, $conversationId);
        if (!$raw || $raw['type'] !== 'group') {
            throw new RuntimeException('Group not found.');
        }
        $role = self::getMemberRole($pdo, $conversationId, $actorId);
        if (!in_array($role, ['owner', 'admin'], true)) {
            throw new RuntimeException('Only group owners and admins can add members.');
        }

        $target = User::findById($pdo, $targetUserId);
        if (!$target || $target['status'] !== 'active') {
            throw new RuntimeException('Selected user not found or unavailable.');
        }

        if (self::isMember($pdo, $conversationId, $targetUserId)) {
            throw new RuntimeException($target['display_name'] . ' is already in this group.');
        }

        $block = self::isBlockedBetween($pdo, $actorId, $targetUserId);
        if ($block['blocked_by_other']) {
            throw new RuntimeException('This user cannot be added to the group.');
        }

        $actor = User::findById($pdo, $actorId);
        $pdo->prepare(
            'INSERT INTO conversation_members (conversation_id, user_id, role) VALUES (:cid, :uid, "member")'
        )->execute(['cid' => $conversationId, 'uid' => $targetUserId]);

        $sysMsg = Message::create(
            $pdo,
            $conversationId,
            $actorId,
            'system',
            ($actor['display_name'] ?? 'Admin') . ' added ' . $target['display_name']
        );

        return [
            'group' => self::getGroupDetailsForUser($pdo, $conversationId, $actorId),
            'added_user' => User::toPublicArray($target, false),
            'system_message' => $sysMsg,
        ];
    }

    public static function removeMember(PDO $pdo, int $conversationId, int $actorId, int $targetUserId): array
    {
        $raw = self::findRawById($pdo, $conversationId);
        if (!$raw || $raw['type'] !== 'group') {
            throw new RuntimeException('Group not found.');
        }
        if ($actorId === $targetUserId) {
            throw new RuntimeException('Use Leave Group to exit this group.');
        }

        $actorRole = self::getMemberRole($pdo, $conversationId, $actorId);
        $targetRole = self::getMemberRole($pdo, $conversationId, $targetUserId);

        if (!in_array($actorRole, ['owner', 'admin'], true)) {
            throw new RuntimeException('You do not have permission to remove members.');
        }
        if ($targetRole === null) {
            throw new RuntimeException('User is not a member of this group.');
        }
        if ($targetRole === 'owner' || ($actorRole === 'admin' && $targetRole === 'admin')) {
            throw new RuntimeException('You cannot remove a member with equal or higher permissions.');
        }

        $actor = User::findById($pdo, $actorId);
        $target = User::findById($pdo, $targetUserId);

        $pdo->prepare('DELETE FROM locked_chats WHERE conversation_id = :cid AND user_id = :uid')
            ->execute(['cid' => $conversationId, 'uid' => $targetUserId]);
        $pdo->prepare('DELETE FROM conversation_members WHERE conversation_id = :cid AND user_id = :uid')
            ->execute(['cid' => $conversationId, 'uid' => $targetUserId]);

        $sysMsg = Message::create(
            $pdo,
            $conversationId,
            $actorId,
            'system',
            ($actor['display_name'] ?? 'Admin') . ' removed ' . ($target['display_name'] ?? 'a member')
        );

        return [
            'group' => self::getGroupDetailsForUser($pdo, $conversationId, $actorId),
            'removed_user_id' => $targetUserId,
            'system_message' => $sysMsg,
        ];
    }

    public static function setMemberRole(PDO $pdo, int $conversationId, int $actorId, int $targetUserId, string $newRole): array
    {
        if (!in_array($newRole, ['admin', 'member'], true)) {
            throw new RuntimeException('Invalid role specified.');
        }
        $raw = self::findRawById($pdo, $conversationId);
        if (!$raw || $raw['type'] !== 'group') {
            throw new RuntimeException('Group not found.');
        }
        if (self::getMemberRole($pdo, $conversationId, $actorId) !== 'owner') {
            throw new RuntimeException('Only the group owner can change admin roles.');
        }
        if ($actorId === $targetUserId) {
            throw new RuntimeException('You cannot change your own owner role.');
        }
        $targetRole = self::getMemberRole($pdo, $conversationId, $targetUserId);
        if ($targetRole === null) {
            throw new RuntimeException('User is not a member of this group.');
        }

        $pdo->prepare('UPDATE conversation_members SET role = :role WHERE conversation_id = :cid AND user_id = :uid')
            ->execute(['role' => $newRole, 'cid' => $conversationId, 'uid' => $targetUserId]);

        $target = User::findById($pdo, $targetUserId);
        $targetName = $target['display_name'] ?? 'A member';
        $notice = $newRole === 'admin'
            ? "{$targetName} was promoted to group admin"
            : "{$targetName} is no longer a group admin";

        $sysMsg = Message::create($pdo, $conversationId, $actorId, 'system', $notice);

        return [
            'group' => self::getGroupDetailsForUser($pdo, $conversationId, $actorId),
            'system_message' => $sysMsg,
        ];
    }

    public static function leaveGroup(PDO $pdo, int $conversationId, int $userId): array
    {
        $raw = self::findRawById($pdo, $conversationId);
        if (!$raw || $raw['type'] !== 'group') {
            throw new RuntimeException('Group not found.');
        }
        $myRole = self::getMemberRole($pdo, $conversationId, $userId);
        if ($myRole === null) {
            throw new RuntimeException('You are not a member of this group.');
        }

        $user = User::findById($pdo, $userId);

        $pdo->prepare('DELETE FROM locked_chats WHERE conversation_id = :cid AND user_id = :uid')
            ->execute(['cid' => $conversationId, 'uid' => $userId]);
        $pdo->prepare('DELETE FROM conversation_members WHERE conversation_id = :cid AND user_id = :uid')
            ->execute(['cid' => $conversationId, 'uid' => $userId]);

        $remainingIds = self::getMemberIds($pdo, $conversationId);
        if (empty($remainingIds)) {
            self::purgeGroupFilesAndRow($pdo, $conversationId, $raw['group_avatar_path'] ?? null);
            return [
                'deleted' => true,
                'remaining_member_ids' => [],
                'system_message' => null,
            ];
        }

        // Transfer ownership if owner left
        if ($myRole === 'owner') {
            $nextOwnerStmt = $pdo->prepare(
                "SELECT user_id FROM conversation_members
                 WHERE conversation_id = :cid
                 ORDER BY FIELD(role, 'admin', 'member'), joined_at ASC
                 LIMIT 1"
            );
            $nextOwnerStmt->execute(['cid' => $conversationId]);
            $nextOwnerId = (int) ($nextOwnerStmt->fetchColumn() ?: 0);
            if ($nextOwnerId > 0) {
                $pdo->prepare('UPDATE conversation_members SET role = "owner" WHERE conversation_id = :cid AND user_id = :uid')
                    ->execute(['cid' => $conversationId, 'uid' => $nextOwnerId]);
            }
        }

        $sysMsg = Message::create(
            $pdo,
            $conversationId,
            $userId,
            'system',
            ($user['display_name'] ?? 'A member') . ' left the group'
        );

        return [
            'deleted' => false,
            'remaining_member_ids' => $remainingIds,
            'system_message' => $sysMsg,
        ];
    }

    public static function deleteGroup(PDO $pdo, int $conversationId, int $actorId): array
    {
        $raw = self::findRawById($pdo, $conversationId);
        if (!$raw || $raw['type'] !== 'group') {
            throw new RuntimeException('Group not found.');
        }
        if (self::getMemberRole($pdo, $conversationId, $actorId) !== 'owner') {
            throw new RuntimeException('Only the group owner can delete this group.');
        }

        $memberIds = self::getMemberIds($pdo, $conversationId);
        self::purgeGroupFilesAndRow($pdo, $conversationId, $raw['group_avatar_path'] ?? null);

        return [
            'deleted' => true,
            'member_ids' => $memberIds,
            'group_name' => (string) ($raw['name'] ?? 'Group'),
        ];
    }

    private static function purgeGroupFilesAndRow(PDO $pdo, int $conversationId, ?string $groupAvatarPath): void
    {
        if (!empty($groupAvatarPath)) {
            UploadService::deleteStoredFile($groupAvatarPath);
        }

        $attStmt = $pdo->prepare(
            'SELECT a.storage_path
             FROM message_attachments a
             INNER JOIN messages m ON m.id = a.message_id
             WHERE m.conversation_id = :cid'
        );
        $attStmt->execute(['cid' => $conversationId]);
        foreach ($attStmt->fetchAll(PDO::FETCH_COLUMN) as $path) {
            if ($path) {
                UploadService::deleteStoredFile((string) $path);
            }
        }

        $pdo->prepare('DELETE FROM conversations WHERE id = :cid')->execute(['cid' => $conversationId]);
    }

    public static function listForUser(PDO $pdo, int $userId, bool $lockedOnly = false, bool $lockedSectionUnlocked = false): array
    {
        $lockCondition = $lockedOnly ? 'lc.id IS NOT NULL' : 'lc.id IS NULL';

        $sql = "
            SELECT
                c.id AS conversation_id,
                c.type AS conversation_type,
                c.name AS group_name,
                c.description AS group_description,
                c.group_avatar_path,
                c.invite_code,
                c.is_public,
                c.created_by,
                c.last_message_id,
                c.last_message_at,
                c.created_at,
                cm_me.role AS my_role,
                cm_me.unread_count,
                cm_me.is_muted,
                (lc.id IS NOT NULL) AS is_locked,
                m.id AS msg_id,
                m.sender_id AS msg_sender_id,
                m.message_type AS msg_type,
                m.body AS msg_body,
                m.status AS msg_status,
                m.is_deleted AS msg_is_deleted,
                m.created_at AS msg_created_at,
                mu.display_name AS msg_sender_name
            FROM conversation_members cm_me
            INNER JOIN conversations c ON c.id = cm_me.conversation_id
            LEFT JOIN locked_chats lc ON lc.conversation_id = c.id AND lc.user_id = cm_me.user_id
            LEFT JOIN messages m ON m.id = c.last_message_id AND m.expires_at > NOW()
            LEFT JOIN users mu ON mu.id = m.sender_id
            WHERE cm_me.user_id = :uid AND {$lockCondition}
            ORDER BY COALESCE(c.last_message_at, c.created_at) DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute(['uid' => $userId]);
        $rows = $stmt->fetchAll() ?: [];

        if (empty($rows)) {
            return [];
        }

        $privateConvIds = [];
        $groupConvIds = [];
        foreach ($rows as $row) {
            if (($row['conversation_type'] ?? 'private') === 'group') {
                $groupConvIds[] = (int) $row['conversation_id'];
            } else {
                $privateConvIds[] = (int) $row['conversation_id'];
            }
        }

        // Batch-load peers for private conversations
        $peersByConv = [];
        if (!empty($privateConvIds)) {
            $ph = implode(',', array_fill(0, count($privateConvIds), '?'));
            $peerStmt = $pdo->prepare(
                "SELECT
                    cm.conversation_id,
                    u.id AS peer_id,
                    u.user_code AS peer_user_code,
                    u.display_name AS peer_display_name,
                    u.is_online AS peer_is_online,
                    u.last_seen_at AS peer_last_seen_at,
                    u.status AS peer_status,
                    p.avatar_path AS peer_avatar_path,
                    p.google_avatar_url AS peer_google_avatar_url,
                    p.bio AS peer_bio,
                    p.status_message AS peer_status_message,
                    p.show_last_seen AS peer_show_last_seen,
                    (SELECT COUNT(*) FROM blocked_users bu WHERE bu.blocker_id = ? AND bu.blocked_id = u.id) AS blocked_by_me,
                    (SELECT COUNT(*) FROM blocked_users bu WHERE bu.blocker_id = u.id AND bu.blocked_id = ?) AS blocked_by_other
                 FROM conversation_members cm
                 INNER JOIN users u ON u.id = cm.user_id
                 INNER JOIN user_profiles p ON p.user_id = u.id
                 WHERE cm.conversation_id IN ({$ph}) AND cm.user_id != ?"
            );
            $peerStmt->execute([$userId, $userId, ...$privateConvIds, $userId]);
            $peerRows = $peerStmt->fetchAll() ?: [];

            $peerIds = array_column($peerRows, 'peer_id');
            $badgesMap = Badge::getForUsers($pdo, $peerIds);

            foreach ($peerRows as $pr) {
                $cid = (int) $pr['conversation_id'];
                $pid = (int) $pr['peer_id'];
                $peersByConv[$cid] = [
                    'blocked_by_me' => ((int) $pr['blocked_by_me']) > 0,
                    'blocked_by_other' => ((int) $pr['blocked_by_other']) > 0,
                    'peer' => [
                        'id' => $pid,
                        'user_code' => $pr['peer_user_code'],
                        'display_name' => $pr['peer_display_name'],
                        'is_online' => (bool) $pr['peer_is_online'],
                        'last_seen_at' => (int) $pr['peer_show_last_seen'] === 1 ? $pr['peer_last_seen_at'] : null,
                        'bio' => $pr['peer_bio'],
                        'status_message' => $pr['peer_status_message'],
                        'avatar_url' => User::resolveAvatarUrl([
                            'id' => $pid,
                            'avatar_path' => $pr['peer_avatar_path'],
                            'google_avatar_url' => $pr['peer_google_avatar_url'],
                        ]),
                        'badges' => $badgesMap[$pid] ?? [],
                    ],
                ];
            }
        }

        // Batch-load member/online counts for group conversations
        $groupCounts = [];
        if (!empty($groupConvIds)) {
            $ph = implode(',', array_fill(0, count($groupConvIds), '?'));
            $cntStmt = $pdo->prepare(
                "SELECT
                    cm.conversation_id,
                    COUNT(*) AS member_count,
                    SUM(CASE WHEN u.is_online = 1 THEN 1 ELSE 0 END) AS online_count
                 FROM conversation_members cm
                 INNER JOIN users u ON u.id = cm.user_id
                 WHERE cm.conversation_id IN ({$ph})
                 GROUP BY cm.conversation_id"
            );
            $cntStmt->execute($groupConvIds);
            foreach ($cntStmt->fetchAll() ?: [] as $gr) {
                $groupCounts[(int) $gr['conversation_id']] = [
                    'member_count' => (int) $gr['member_count'],
                    'online_count' => (int) $gr['online_count'],
                ];
            }
        }

        $list = [];
        foreach ($rows as $row) {
            $cid = (int) $row['conversation_id'];
            $type = ($row['conversation_type'] ?? 'private') === 'group' ? 'group' : 'private';
            $isLocked = (bool) $row['is_locked'];
            $maskContent = $isLocked && !$lockedSectionUnlocked;

            $preview = self::formatPreview($row, $maskContent, $type === 'group', $userId);

            $base = [
                'id' => $cid,
                'type' => $type,
                'is_locked' => $isLocked,
                'is_muted' => (bool) $row['is_muted'],
                'unread_count' => (int) $row['unread_count'],
                'last_message_at' => $row['msg_created_at'] ?? $row['last_message_at'] ?? $row['created_at'],
                'last_message' => $row['msg_id'] ? [
                    'id' => (int) $row['msg_id'],
                    'sender_id' => (int) $row['msg_sender_id'],
                    'sender_name' => $row['msg_sender_name'] ?? null,
                    'type' => $maskContent ? 'locked' : $row['msg_type'],
                    'preview' => $preview,
                    'status' => $row['msg_status'],
                    'created_at' => $row['msg_created_at'],
                ] : null,
            ];

            if ($type === 'group') {
                $counts = $groupCounts[$cid] ?? ['member_count' => 1, 'online_count' => 0];
                $base['blocked_by_me'] = false;
                $base['blocked_by_other'] = false;
                $base['peer'] = null;
                $base['group'] = [
                    'id' => $cid,
                    'name' => (string) ($row['group_name'] ?? 'Group'),
                    'description' => (string) ($row['group_description'] ?? ''),
                    'invite_code' => (string) ($row['invite_code'] ?? ''),
                    'is_public' => (bool) $row['is_public'],
                    'avatar_url' => self::resolveGroupAvatarUrl($row),
                    'has_custom_avatar' => !empty($row['group_avatar_path']),
                    'member_count' => $counts['member_count'],
                    'online_count' => $counts['online_count'],
                    'my_role' => (string) ($row['my_role'] ?? 'member'),
                    'created_by' => $row['created_by'] !== null ? (int) $row['created_by'] : null,
                ];
                $list[] = $base;
            } else {
                if (!isset($peersByConv[$cid])) {
                    continue;
                }
                $base['blocked_by_me'] = $peersByConv[$cid]['blocked_by_me'];
                $base['blocked_by_other'] = $peersByConv[$cid]['blocked_by_other'];
                $base['peer'] = $peersByConv[$cid]['peer'];
                $base['group'] = null;
                $list[] = $base;
            }
        }

        return $list;
    }

    public static function getForUser(PDO $pdo, int $conversationId, int $userId): ?array
    {
        $all = array_merge(
            self::listForUser($pdo, $userId, false, true),
            self::listForUser($pdo, $userId, true, true)
        );
        foreach ($all as $conv) {
            if ((int) $conv['id'] === $conversationId) {
                return $conv;
            }
        }
        return null;
    }

    public static function countLockedForUser(PDO $pdo, int $userId): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM locked_chats WHERE user_id = :uid');
        $stmt->execute(['uid' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    private static function formatPreview(array $row, bool $maskContent, bool $isGroup, int $viewerId): string
    {
        if ($maskContent) {
            return 'Locked message';
        }
        if (empty($row['msg_id'])) {
            return $isGroup ? 'Group created' : 'Start a conversation';
        }
        if ((int) $row['msg_is_deleted'] === 1) {
            return 'Message deleted';
        }
        if ($row['msg_type'] === 'system') {
            return mb_substr((string) ($row['msg_body'] ?? 'Group update'), 0, 80);
        }

        $content = match ($row['msg_type']) {
            'image' => 'Photo' . (!empty($row['msg_body']) ? ': ' . mb_substr((string) $row['msg_body'], 0, 50) : ''),
            'video' => 'Video' . (!empty($row['msg_body']) ? ': ' . mb_substr((string) $row['msg_body'], 0, 50) : ''),
            'voice' => 'Voice note',
            'file' => 'Attachment',
            'sticker' => 'Sticker',
            'call' => (string) ($row['msg_body'] ?: 'Call'),
            default => mb_substr((string) ($row['msg_body'] ?? ''), 0, 80),
        };

        if ($isGroup && $row['msg_type'] !== 'call') {
            $senderPrefix = ((int) $row['msg_sender_id'] === $viewerId)
                ? 'You'
                : (string) ($row['msg_sender_name'] ?? 'Member');
            return $senderPrefix . ': ' . $content;
        }

        return $content;
    }
}
