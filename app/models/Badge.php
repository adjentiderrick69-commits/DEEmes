<?php
declare(strict_types=1);

namespace App\Models;

use PDO;

final class Badge
{
    public static function getForUser(PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare(
            'SELECT vb.id, vb.slug, vb.name, vb.tag_label, vb.color_hex, vb.icon_name, vb.description, ub.assigned_at
             FROM user_badges ub
             INNER JOIN verification_badges vb ON vb.id = ub.badge_id
             WHERE ub.user_id = :uid
             ORDER BY vb.id ASC'
        );
        $stmt->execute(['uid' => $userId]);
        return $stmt->fetchAll() ?: [];
    }

    public static function getForUsers(PDO $pdo, array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT ub.user_id, vb.id, vb.slug, vb.name, vb.tag_label, vb.color_hex, vb.icon_name
             FROM user_badges ub
             INNER JOIN verification_badges vb ON vb.id = ub.badge_id
             WHERE ub.user_id IN ({$placeholders})
             ORDER BY vb.id ASC"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $uid = (int) $row['user_id'];
            unset($row['user_id']);
            $map[$uid][] = $row;
        }
        return $map;
    }

    public static function listAll(PDO $pdo): array
    {
        return $pdo->query('SELECT id, slug, name, tag_label, color_hex, icon_name, description, created_at FROM verification_badges ORDER BY id ASC')->fetchAll() ?: [];
    }
}
