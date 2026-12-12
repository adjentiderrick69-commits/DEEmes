<?php
declare(strict_types=1);

namespace App\Models;

use App\Services\UserCodeService;
use PDO;
use RuntimeException;

final class User
{
    public static function findById(PDO $pdo, int $userId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT u.id, u.google_id, u.user_code, u.email, u.display_name, u.status,
                    u.suspension_reason, u.suspended_until, u.is_online, u.last_seen_at, u.created_at,
                    p.avatar_path, p.google_avatar_url, p.bio, p.status_message,
                    p.theme_mode, p.show_last_seen, p.show_read_receipts, p.chat_lock_enabled
             FROM users u
             INNER JOIN user_profiles p ON p.user_id = u.id
             WHERE u.id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['badges'] = Badge::getForUser($pdo, (int) $row['id']);
        $row['avatar_url'] = self::resolveAvatarUrl($row);
        return $row;
    }

    /**
     * Exact case-sensitive 5-character lookup using BINARY comparison.
     */
    public static function findByCode(PDO $pdo, string $code): ?array
    {
        if (!UserCodeService::isValidFormat($code)) {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT u.id, u.user_code, u.display_name, u.status, u.is_online, u.last_seen_at,
                    p.avatar_path, p.google_avatar_url, p.bio, p.status_message, p.show_last_seen
             FROM users u
             INNER JOIN user_profiles p ON p.user_id = u.id
             WHERE BINARY u.user_code = :code AND u.status = "active"
             LIMIT 1'
        );
        $stmt->execute(['code' => $code]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $row['badges'] = Badge::getForUser($pdo, (int) $row['id']);
        $row['avatar_url'] = self::resolveAvatarUrl($row);
        return $row;
    }

    public static function findOrCreateFromGoogle(PDO $pdo, array $googleProfile): array
    {
        $googleId = (string) $googleProfile['google_id'];
        $email = strtolower(trim((string) $googleProfile['email']));
        $name = (string) $googleProfile['name'];
        $picture = $googleProfile['picture'] ?? null;

        // 1. Check existing by google_id
        $stmt = $pdo->prepare('SELECT id, status, suspension_reason, suspended_until FROM users WHERE google_id = :gid LIMIT 1');
        $stmt->execute(['gid' => $googleId]);
        $existing = $stmt->fetch();

        // 2. Prevent duplicate accounts by email
        if (!$existing) {
            $stmtEmail = $pdo->prepare('SELECT id, status, suspension_reason, suspended_until FROM users WHERE email = :email LIMIT 1');
            $stmtEmail->execute(['email' => $email]);
            $existing = $stmtEmail->fetch();
            if ($existing) {
                $pdo->prepare('UPDATE users SET google_id = :gid WHERE id = :id')
                    ->execute(['gid' => $googleId, 'id' => $existing['id']]);
            }
        }

        if ($existing) {
            // Check temporary suspension auto-expiry
            if ($existing['status'] === 'suspended' && !empty($existing['suspended_until']) && strtotime((string) $existing['suspended_until']) <= time()) {
                $pdo->prepare('UPDATE users SET status = "active", suspension_reason = NULL, suspended_until = NULL WHERE id = :id')
                    ->execute(['id' => $existing['id']]);
                $existing['status'] = 'active';
            }

            if ($existing['status'] !== 'active') {
                $reason = $existing['suspension_reason'] ?: 'Account restricted by administration.';
                throw new RuntimeException("Your account is {$existing['status']}: {$reason}");
            }

            if ($picture !== null) {
                $pdo->prepare('UPDATE user_profiles SET google_avatar_url = :pic WHERE user_id = :uid')
                    ->execute(['pic' => $picture, 'uid' => $existing['id']]);
            }

            return self::findById($pdo, (int) $existing['id']) ?? throw new RuntimeException('Failed to load user profile.');
        }

        // 3. First-time registration: generate unique 5-char case-sensitive ID and create user + profile
        $pdo->beginTransaction();
        try {
            $userCode = UserCodeService::generateUniqueCode($pdo);
            $ins = $pdo->prepare(
                'INSERT INTO users (google_id, user_code, email, display_name, status, is_online, last_seen_at)
                 VALUES (:gid, :code, :email, :name, "active", 1, NOW())'
            );
            $ins->execute([
                'gid' => $googleId,
                'code' => $userCode,
                'email' => $email,
                'name' => $name !== '' ? $name : 'DEE User',
            ]);
            $userId = (int) $pdo->lastInsertId();

            $insProfile = $pdo->prepare(
                'INSERT INTO user_profiles (user_id, google_avatar_url) VALUES (:uid, :pic)'
            );
            $insProfile->execute(['uid' => $userId, 'pic' => $picture]);

            $pdo->commit();
            return self::findById($pdo, $userId) ?? throw new RuntimeException('Failed to create user.');
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function search(PDO $pdo, string $query, int $excludeUserId, int $limit = 15): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        // If exact 5-char alphanumeric format, prioritize exact case-sensitive match first!
        $exactMatch = null;
        if (UserCodeService::isValidFormat($query)) {
            $exact = self::findByCode($pdo, $query);
            if ($exact && (int) $exact['id'] !== $excludeUserId) {
                $exactMatch = $exact;
            }
        }

        $stmt = $pdo->prepare(
            'SELECT u.id, u.user_code, u.display_name, u.is_online, u.last_seen_at,
                    p.avatar_path, p.google_avatar_url, p.bio, p.status_message, p.show_last_seen
             FROM users u
             INNER JOIN user_profiles p ON p.user_id = u.id
             WHERE u.status = "active"
               AND u.id != :me
               AND (BINARY u.user_code = :exact OR u.display_name LIKE :likeName)
               AND u.id NOT IN (SELECT blocker_id FROM blocked_users WHERE blocked_id = :me2)
             ORDER BY (BINARY u.user_code = :exact2) DESC, u.is_online DESC, u.display_name ASC
             LIMIT :lim'
        );
        $stmt->bindValue('me', $excludeUserId, PDO::PARAM_INT);
        $stmt->bindValue('me2', $excludeUserId, PDO::PARAM_INT);
        $stmt->bindValue('exact', $query, PDO::PARAM_STR);
        $stmt->bindValue('exact2', $query, PDO::PARAM_STR);
        $stmt->bindValue('likeName', '%' . $query . '%', PDO::PARAM_STR);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll() ?: [];
        $ids = array_column($rows, 'id');
        $badgesMap = Badge::getForUsers($pdo, $ids);

        $results = [];
        foreach ($rows as $row) {
            $uid = (int) $row['id'];
            $results[] = [
                'id' => $uid,
                'user_code' => $row['user_code'],
                'display_name' => $row['display_name'],
                'is_online' => (bool) $row['is_online'],
                'last_seen_at' => (int) $row['show_last_seen'] === 1 ? $row['last_seen_at'] : null,
                'bio' => $row['bio'],
                'status_message' => $row['status_message'],
                'avatar_url' => self::resolveAvatarUrl($row),
                'badges' => $badgesMap[$uid] ?? [],
                'exact_code_match' => ($exactMatch !== null && (int) $exactMatch['id'] === $uid),
            ];
        }

        return $results;
    }

    public static function resolveAvatarUrl(array $userRow): ?string
    {
        if (!empty($userRow['avatar_path'])) {
            return app_url('api/media.php?type=avatar&user_id=' . (int) ($userRow['id'] ?? $userRow['user_id'] ?? 0) . '&v=' . substr(md5((string) $userRow['avatar_path']), 0, 8));
        }
        if (!empty($userRow['google_avatar_url'])) {
            return (string) $userRow['google_avatar_url'];
        }
        return null;
    }

    public static function toPublicArray(array $userRow, bool $includePrivate = false): array
    {
        $data = [
            'id' => (int) $userRow['id'],
            'user_code' => $userRow['user_code'],
            'display_name' => $userRow['display_name'],
            'avatar_url' => $userRow['avatar_url'] ?? self::resolveAvatarUrl($userRow),
            'bio' => $userRow['bio'] ?? '',
            'status_message' => $userRow['status_message'] ?? '',
            'is_online' => (bool) ($userRow['is_online'] ?? false),
            'last_seen_at' => ((int) ($userRow['show_last_seen'] ?? 1) === 1 || $includePrivate) ? ($userRow['last_seen_at'] ?? null) : null,
            'badges' => $userRow['badges'] ?? [],
        ];

        if ($includePrivate) {
            $data['email'] = $userRow['email'] ?? '';
            $data['theme_mode'] = $userRow['theme_mode'] ?? 'dark';
            $data['show_last_seen'] = (bool) ($userRow['show_last_seen'] ?? true);
            $data['show_read_receipts'] = (bool) ($userRow['show_read_receipts'] ?? true);
            $data['chat_lock_enabled'] = (bool) ($userRow['chat_lock_enabled'] ?? false);
            $data['has_custom_avatar'] = !empty($userRow['avatar_path']);
            $data['created_at'] = $userRow['created_at'] ?? null;
        }

        return $data;
    }
}
