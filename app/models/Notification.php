<?php
declare(strict_types=1);

namespace App\Models;

use PDO;

final class Notification
{
    public static function create(
        PDO $pdo,
        int $userId,
        string $type,
        string $title,
        string $body,
        bool $isMasked = false,
        ?string $referenceType = null,
        ?int $referenceId = null
    ): int {
        $stmt = $pdo->prepare(
            'INSERT INTO notifications (user_id, type, title, body, is_masked, reference_type, reference_id)
             VALUES (:uid, :type, :title, :body, :masked, :rtype, :rid)'
        );
        $stmt->execute([
            'uid' => $userId,
            'type' => $type,
            'title' => mb_substr($title, 0, 150),
            'body' => mb_substr($body, 0, 500),
            'masked' => $isMasked ? 1 : 0,
            'rtype' => $referenceType,
            'rid' => $referenceId,
        ]);
        return (int) $pdo->lastInsertId();
    }

    public static function listForUser(PDO $pdo, int $userId, int $limit = 25): array
    {
        $stmt = $pdo->prepare(
            'SELECT id, type, title, body, is_masked, reference_type, reference_id, is_read, created_at
             FROM notifications
             WHERE user_id = :uid
             ORDER BY created_at DESC
             LIMIT :lim'
        );
        $stmt->bindValue('uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue('lim', max(1, min(50, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public static function markAllRead(PDO $pdo, int $userId): void
    {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = :uid AND is_read = 0')
            ->execute(['uid' => $userId]);
    }
}
