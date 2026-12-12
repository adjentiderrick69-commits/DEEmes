<?php
declare(strict_types=1);

namespace App\Models;

use PDO;

final class Sticker
{
    public static function listActive(PDO $pdo): array
    {
        $stmt = $pdo->query(
            'SELECT id, pack_name, slug, title, file_path, is_animated, sort_order
             FROM stickers
             WHERE is_active = 1
             ORDER BY pack_name ASC, sort_order ASC, id ASC'
        );
        $rows = $stmt->fetchAll() ?: [];
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'pack_name' => $row['pack_name'],
            'slug' => $row['slug'],
            'title' => $row['title'],
            'url' => app_url($row['file_path']),
            'is_animated' => (bool) $row['is_animated'],
        ], $rows);
    }
}
