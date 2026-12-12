<?php
declare(strict_types=1);

/**
 * Authenticated Private Media Delivery Endpoint.
 * Serves user avatars and private message attachments (images, videos, voice notes, files)
 * ONLY after verifying session authentication, conversation membership, and Chat Lock status.
 * Supports HTTP Range requests for smooth HTML5 video and voice note seeking.
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Models\Conversation;
use App\Services\ChatLockService;
use App\Services\UploadService;

start_secure_session();
send_security_headers();

$type = (string) ($_GET['type'] ?? '');
$pdo = Database::getConnection();

// Allow authenticated regular users OR authenticated admins to view avatars
$isAdmin = !empty($_SESSION['admin_id']);
$user = $isAdmin ? null : AuthMiddleware::requireUser(false);

if ($type === 'avatar') {
    $targetUserId = (int) ($_GET['user_id'] ?? 0);
    if ($targetUserId <= 0) {
        http_response_code(404);
        exit;
    }
    $stmt = $pdo->prepare('SELECT avatar_path FROM user_profiles WHERE user_id = :uid LIMIT 1');
    $stmt->execute(['uid' => $targetUserId]);
    $relPath = (string) ($stmt->fetchColumn() ?: '');
    $fullPath = $relPath !== '' ? UploadService::resolveAbsolutePath($relPath) : null;
    if ($fullPath === null || !is_file($fullPath)) {
        http_response_code(404);
        exit;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) ($finfo->file($fullPath) ?: 'image/png');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($fullPath));
    header('Cache-Control: private, max-age=86400');
    readfile($fullPath);
    exit;
}

if ($type === 'group_avatar') {
    $convId = (int) ($_GET['conversation_id'] ?? 0);
    if ($convId <= 0) {
        http_response_code(404);
        exit;
    }
    $stmt = $pdo->prepare('SELECT group_avatar_path, is_public FROM conversations WHERE id = :cid AND type = "group" LIMIT 1');
    $stmt->execute(['cid' => $convId]);
    $row = $stmt->fetch();
    if (!$row || empty($row['group_avatar_path'])) {
        http_response_code(404);
        exit;
    }
    // Private group avatars require membership (or admin)
    if (!$isAdmin && (int) $row['is_public'] !== 1) {
        if ($user === null || !Conversation::isMember($pdo, $convId, (int) $user['id'])) {
            http_response_code(403);
            exit;
        }
    }
    $fullPath = UploadService::resolveAbsolutePath((string) $row['group_avatar_path']);
    if ($fullPath === null || !is_file($fullPath)) {
        http_response_code(404);
        exit;
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) ($finfo->file($fullPath) ?: 'image/png');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($fullPath));
    header('Cache-Control: private, max-age=86400');
    readfile($fullPath);
    exit;
}

if ($type === 'attachment') {
    if ($user === null) {
        http_response_code(403);
        exit;
    }

    $attId = (int) ($_GET['id'] ?? 0);
    $download = !empty($_GET['download']);

    $stmt = $pdo->prepare(
        'SELECT a.id, a.original_name, a.storage_path, a.mime_type, a.file_size,
                m.conversation_id, m.is_deleted, m.expires_at
         FROM message_attachments a
         INNER JOIN messages m ON m.id = a.message_id
         WHERE a.id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $attId]);
    $att = $stmt->fetch();

    if (!$att || (int) $att['is_deleted'] === 1 || strtotime((string) $att['expires_at']) <= time()) {
        http_response_code(404);
        exit;
    }

    $convId = (int) $att['conversation_id'];
    if (!Conversation::isMember($pdo, $convId, (int) $user['id'])) {
        http_response_code(403);
        exit;
    }
    if (Conversation::isLockedForUser($pdo, $convId, (int) $user['id']) && !ChatLockService::isUnlockedInSession()) {
        http_response_code(403);
        exit;
    }

    $fullPath = UploadService::resolveAbsolutePath((string) $att['storage_path']);
    if ($fullPath === null || !is_file($fullPath)) {
        http_response_code(404);
        exit;
    }

    $fileSize = (int) filesize($fullPath);
    $mime = (string) $att['mime_type'];
    $safeName = str_replace(['"', "\r", "\n"], '', (string) $att['original_name']);

    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=3600');
    if ($download || (!str_starts_with($mime, 'image/') && !str_starts_with($mime, 'video/') && !str_starts_with($mime, 'audio/'))) {
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
    } else {
        header('Content-Disposition: inline; filename="' . $safeName . '"');
    }

    // Handle HTTP Byte-Range for audio/video scrubbing
    $range = $_SERVER['HTTP_RANGE'] ?? null;
    if (is_string($range) && preg_match('/bytes=(\d*)-(\d*)/', $range, $matches)) {
        $start = $matches[1] !== '' ? (int) $matches[1] : 0;
        $end = $matches[2] !== '' ? (int) $matches[2] : ($fileSize - 1);
        $end = min($end, $fileSize - 1);

        if ($start > $end || $start >= $fileSize) {
            http_response_code(416);
            header("Content-Range: bytes */{$fileSize}");
            exit;
        }

        $length = ($end - $start) + 1;
        http_response_code(206);
        header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
        header('Content-Length: ' . $length);

        $fp = fopen($fullPath, 'rb');
        if ($fp !== false) {
            fseek($fp, $start);
            $remaining = $length;
            while ($remaining > 0 && !feof($fp)) {
                $chunk = fread($fp, min(65536, $remaining));
                if ($chunk === false) {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
            fclose($fp);
        }
        exit;
    }

    header('Content-Length: ' . $fileSize);
    readfile($fullPath);
    exit;
}

http_response_code(400);
echo 'Invalid media request.';
