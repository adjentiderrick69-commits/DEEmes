<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\Sticker;

final class StickerController
{
    public static function index(): void
    {
        $pdo = Database::getConnection();
        json_response([
            'ok' => true,
            'stickers' => Sticker::listActive($pdo),
        ]);
    }
}
