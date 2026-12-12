<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Strict server-side file upload validator and private storage manager.
 */
final class UploadService
{
    private const IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    private const VIDEO_MIMES = [
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'video/ogg' => 'ogv',
    ];

    private const VOICE_MIMES = [
        'audio/webm' => 'webm',
        'audio/ogg' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'video/webm' => 'webm', // Some browsers tag audio-only MediaRecorder blobs as video/webm
    ];

    private const FILE_MIMES = [
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/zip' => 'zip',
        'application/x-zip-compressed' => 'zip',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/json' => 'json',
        'audio/mpeg' => 'mp3',
        'audio/wav' => 'wav',
    ];

    public static function saveAvatar(array $file): array
    {
        self::assertUploadOk($file);
        $max = (int) app_config('uploads.max_avatar_size', 5 * 1024 * 1024);
        if ((int) $file['size'] > $max) {
            throw new RuntimeException('Avatar image exceeds the maximum size limit of 5 MB.');
        }

        $mime = self::detectMime((string) $file['tmp_name']);
        if (!isset(self::IMAGE_MIMES[$mime])) {
            throw new RuntimeException('Invalid avatar format. Allowed formats: JPEG, PNG, GIF, WebP.');
        }

        $imgInfo = @getimagesize((string) $file['tmp_name']);
        if ($imgInfo === false) {
            throw new RuntimeException('Uploaded file is not a valid image.');
        }

        return self::persistFile($file, 'avatars', $mime, self::IMAGE_MIMES[$mime], (int) $imgInfo[0], (int) $imgInfo[1]);
    }

    public static function saveMessageAttachment(array $file, ?string $hintType = null): array
    {
        self::assertUploadOk($file);
        $mime = self::detectMime((string) $file['tmp_name']);
        $size = (int) $file['size'];

        if ($hintType === 'voice') {
            $max = (int) app_config('uploads.max_voice_size', 15 * 1024 * 1024);
            if ($size > $max) {
                throw new RuntimeException('Voice note exceeds maximum allowed size (15 MB).');
            }
            if (!isset(self::VOICE_MIMES[$mime])) {
                throw new RuntimeException('Unsupported voice note audio format (' . $mime . ').');
            }
            $saved = self::persistFile($file, 'voice', $mime === 'video/webm' ? 'audio/webm' : $mime, self::VOICE_MIMES[$mime]);
            $saved['message_type'] = 'voice';
            return $saved;
        }

        if (isset(self::IMAGE_MIMES[$mime])) {
            $max = (int) app_config('uploads.max_image_size', 10 * 1024 * 1024);
            if ($size > $max) {
                throw new RuntimeException('Image exceeds maximum size limit (10 MB).');
            }
            $imgInfo = @getimagesize((string) $file['tmp_name']);
            if ($imgInfo === false) {
                throw new RuntimeException('Corrupted or invalid image file.');
            }
            $saved = self::persistFile($file, 'messages', $mime, self::IMAGE_MIMES[$mime], (int) $imgInfo[0], (int) $imgInfo[1]);
            $saved['message_type'] = 'image';
            return $saved;
        }

        if (isset(self::VIDEO_MIMES[$mime])) {
            $max = (int) app_config('uploads.max_video_size', 50 * 1024 * 1024);
            if ($size > $max) {
                throw new RuntimeException('Video exceeds maximum size limit (50 MB).');
            }
            $saved = self::persistFile($file, 'messages', $mime, self::VIDEO_MIMES[$mime]);
            $saved['message_type'] = 'video';
            return $saved;
        }

        if (isset(self::FILE_MIMES[$mime])) {
            $max = (int) app_config('uploads.max_file_size', 25 * 1024 * 1024);
            if ($size > $max) {
                throw new RuntimeException('File attachment exceeds maximum size limit (25 MB).');
            }
            $saved = self::persistFile($file, 'messages', $mime, self::FILE_MIMES[$mime]);
            $saved['message_type'] = 'file';
            return $saved;
        }

        throw new RuntimeException('Unsupported or restricted file type (' . $mime . ').');
    }

    public static function deleteStoredFile(?string $relativePath): void
    {
        if (!$relativePath) {
            return;
        }
        $fullPath = self::resolveAbsolutePath($relativePath);
        if ($fullPath !== null && is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    public static function resolveAbsolutePath(string $relativePath): ?string
    {
        $base = realpath((string) app_config('app.storage_path') . DIRECTORY_SEPARATOR . 'uploads');
        if ($base === false) {
            return null;
        }
        $clean = ltrim(str_replace(['..', '\\'], ['', '/'], $relativePath), '/');
        $candidate = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
        $real = realpath($candidate);
        if ($real === false || !str_starts_with($real, $base)) {
            return null;
        }
        return $real;
    }

    private static function persistFile(
        array $file,
        string $subDir,
        string $mime,
        string $ext,
        ?int $width = null,
        ?int $height = null
    ): array {
        $dateSegment = date('Y/m');
        $uploadRoot = (string) app_config('app.storage_path') . DIRECTORY_SEPARATOR . 'uploads';
        $targetDir = $uploadRoot . DIRECTORY_SEPARATOR . $subDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dateSegment);

        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true)) {
            throw new RuntimeException('Failed to create secure upload directory.');
        }

        $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
        $targetPath = $targetDir . DIRECTORY_SEPARATOR . $storedName;

        $tmp = (string) $file['tmp_name'];
        $moved = is_uploaded_file($tmp) ? @move_uploaded_file($tmp, $targetPath) : @rename($tmp, $targetPath);
        if (!$moved) {
            throw new RuntimeException('Failed to store uploaded file securely.');
        }

        $origName = basename((string) ($file['name'] ?? ('file.' . $ext)));
        $origName = preg_replace('/[^\w\.\-\(\) ]+/u', '_', $origName) ?? ('file.' . $ext);
        $origName = mb_substr(trim($origName), 0, 200) ?: ('file.' . $ext);

        return [
            'original_name' => $origName,
            'stored_name' => $storedName,
            'storage_path' => "{$subDir}/{$dateSegment}/{$storedName}",
            'mime_type' => $mime,
            'file_size' => (int) filesize($targetPath),
            'width' => $width,
            'height' => $height,
        ];
    }

    private static function assertUploadOk(array $file): void
    {
        if (!isset($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
            $code = (int) ($file['error'] ?? -1);
            $msg = match ($code) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds server size limits.',
                UPLOAD_ERR_PARTIAL => 'File was only partially uploaded.',
                UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                default => 'File upload failed.',
            };
            throw new RuntimeException($msg);
        }
        if (empty($file['tmp_name']) || !is_file((string) $file['tmp_name'])) {
            throw new RuntimeException('Uploaded temporary file is missing.');
        }
    }

    private static function detectMime(string $filePath): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($filePath);
        return is_string($mime) ? strtolower(trim($mime)) : 'application/octet-stream';
    }
}
