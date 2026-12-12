<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\User;
use App\Services\SecurityService;
use App\Services\UploadService;
use App\Services\WebSocketBridge;

final class ProfileController
{
    public static function me(array $user): void
    {
        $pdo = Database::getConnection();
        $full = User::findById($pdo, (int) $user['id']);
        json_response([
            'ok' => true,
            'user' => User::toPublicArray($full, true),
        ]);
    }

    public static function update(array $user): void
    {
        $body = read_json_body();
        $pdo = Database::getConnection();

        $displayName = isset($body['display_name'])
            ? SecurityService::sanitizePlainText((string) $body['display_name'], 100)
            : (string) $user['display_name'];

        if (mb_strlen($displayName, 'UTF-8') < 2) {
            json_response(['ok' => false, 'error' => 'Display name must be at least 2 characters.'], 422);
        }

        $bio = isset($body['bio'])
            ? SecurityService::sanitizePlainText((string) $body['bio'], 300)
            : (string) $user['bio'];

        $statusMessage = isset($body['status_message'])
            ? SecurityService::sanitizePlainText((string) $body['status_message'], 120)
            : (string) $user['status_message'];

        $themeMode = (string) ($body['theme_mode'] ?? $user['theme_mode']);
        if (!in_array($themeMode, ['light', 'dark', 'system'], true)) {
            $themeMode = 'dark';
        }

        $showLastSeen = array_key_exists('show_last_seen', $body) ? ((bool) $body['show_last_seen'] ? 1 : 0) : (int) $user['show_last_seen'];
        $showReadReceipts = array_key_exists('show_read_receipts', $body) ? ((bool) $body['show_read_receipts'] ? 1 : 0) : (int) $user['show_read_receipts'];

        $pdo->prepare('UPDATE users SET display_name = :dn WHERE id = :id')
            ->execute(['dn' => $displayName, 'id' => $user['id']]);

        $pdo->prepare(
            'UPDATE user_profiles
             SET bio = :bio, status_message = :sm, theme_mode = :tm,
                 show_last_seen = :sls, show_read_receipts = :srr
             WHERE user_id = :uid'
        )->execute([
            'bio' => $bio,
            'sm' => $statusMessage,
            'tm' => $themeMode,
            'sls' => $showLastSeen,
            'srr' => $showReadReceipts,
            'uid' => $user['id'],
        ]);

        $updated = User::findById($pdo, (int) $user['id']);
        $public = User::toPublicArray($updated, true);

        self::notifyPeersOfProfileChange($pdo, (int) $user['id'], User::toPublicArray($updated, false));

        json_response(['ok' => true, 'user' => $public]);
    }

    public static function uploadAvatar(array $user): void
    {
        if (empty($_FILES['avatar'])) {
            json_response(['ok' => false, 'error' => 'Please choose an image file to upload.'], 400);
        }

        try {
            $saved = UploadService::saveAvatar($_FILES['avatar']);
        } catch (\Throwable $e) {
            json_response(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        $pdo = Database::getConnection();
        $oldPath = (string) ($user['avatar_path'] ?? '');
        $pdo->prepare('UPDATE user_profiles SET avatar_path = :ap WHERE user_id = :uid')
            ->execute(['ap' => $saved['storage_path'], 'uid' => $user['id']]);

        if ($oldPath !== '') {
            UploadService::deleteStoredFile($oldPath);
        }

        $updated = User::findById($pdo, (int) $user['id']);
        self::notifyPeersOfProfileChange($pdo, (int) $user['id'], User::toPublicArray($updated, false));

        json_response(['ok' => true, 'user' => User::toPublicArray($updated, true)]);
    }

    public static function removeAvatar(array $user): void
    {
        $pdo = Database::getConnection();
        $oldPath = (string) ($user['avatar_path'] ?? '');

        $pdo->prepare('UPDATE user_profiles SET avatar_path = NULL, google_avatar_url = NULL WHERE user_id = :uid')
            ->execute(['uid' => $user['id']]);

        if ($oldPath !== '') {
            UploadService::deleteStoredFile($oldPath);
        }

        $updated = User::findById($pdo, (int) $user['id']);
        self::notifyPeersOfProfileChange($pdo, (int) $user['id'], User::toPublicArray($updated, false));

        json_response(['ok' => true, 'user' => User::toPublicArray($updated, true)]);
    }

    private static function notifyPeersOfProfileChange(\PDO $pdo, int $userId, array $publicProfile): void
    {
        $stmt = $pdo->prepare(
            'SELECT DISTINCT cm2.user_id
             FROM conversation_members cm1
             INNER JOIN conversation_members cm2 ON cm2.conversation_id = cm1.conversation_id AND cm2.user_id != cm1.user_id
             WHERE cm1.user_id = :uid'
        );
        $stmt->execute(['uid' => $userId]);
        $peerIds = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
        if (!empty($peerIds)) {
            WebSocketBridge::publish($peerIds, [
                'type' => 'profile_updated',
                'user' => $publicProfile,
            ]);
        }
    }
}
