<?php
declare(strict_types=1);

$rootPath = dirname(__DIR__, 2);

$configuredBasePath = trim((string) env('APP_BASE_PATH', 'auto'));
$detectedBasePath = (string) ($GLOBALS['DEE_DETECTED_BASE_PATH'] ?? '');
$basePath = ($configuredBasePath === '' || strtolower($configuredBasePath) === 'auto')
    ? $detectedBasePath
    : '/' . trim($configuredBasePath, '/');
if ($basePath === '/') {
    $basePath = '';
}

$configuredAppUrl = trim((string) env('APP_URL', 'auto'));
$appUrl = ($configuredAppUrl === '' || strtolower($configuredAppUrl) === 'auto')
    ? rtrim(detect_app_origin() . $basePath, '/')
    : rtrim($configuredAppUrl, '/');

$configuredRedirectUri = trim((string) env('GOOGLE_REDIRECT_URI', 'auto'));
$googleRedirectUri = ($configuredRedirectUri === '' || strtolower($configuredRedirectUri) === 'auto')
    ? $appUrl . '/auth/google-callback.php'
    : $configuredRedirectUri;

$wsPort = (int) env('WS_PORT', 8080);
$configuredWsPublic = trim((string) env('WS_PUBLIC_URL', 'auto'));
if ($configuredWsPublic === '' || strtolower($configuredWsPublic) === 'auto') {
    $hostHeader = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $hostOnly = preg_replace('/:\d+$/', '', $hostHeader) ?: 'localhost';
    $wsScheme = is_https() ? 'wss' : 'ws';
    $wsPublicUrl = "{$wsScheme}://{$hostOnly}:{$wsPort}";
} else {
    $wsPublicUrl = $configuredWsPublic;
}

$iceServersRaw = (string) env('WEBRTC_ICE_SERVERS', '[{"urls":["stun:stun.l.google.com:19302","stun:stun1.l.google.com:19302"]}]');
$iceServers = json_decode($iceServersRaw, true);
if (!is_array($iceServers) || empty($iceServers)) {
    $iceServers = [
        ['urls' => ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302']],
    ];
}

return [
    'app' => [
        'name' => (string) env('APP_NAME', 'DEE MESSAGING'),
        'env' => (string) env('APP_ENV', 'production'),
        'debug' => (bool) env('APP_DEBUG', false),
        'url' => $appUrl,
        'base_path' => $basePath,
        'timezone' => (string) env('APP_TIMEZONE', 'UTC'),
        'key' => (string) env('APP_KEY', 'dee_messaging_default_dev_key_replace_in_production'),
        'root_path' => $rootPath,
        'storage_path' => $rootPath . DIRECTORY_SEPARATOR . 'storage',
    ],
    'db' => [
        'host' => (string) env('DB_HOST', '127.0.0.1'),
        'port' => (int) env('DB_PORT', 3306),
        'name' => (string) env('DB_NAME', 'dee_messaging'),
        'user' => (string) env('DB_USER', 'root'),
        'pass' => (string) env('DB_PASS', ''),
        'charset' => (string) env('DB_CHARSET', 'utf8mb4'),
    ],
    'google' => [
        'client_id' => (string) env('GOOGLE_CLIENT_ID', ''),
        'client_secret' => (string) env('GOOGLE_CLIENT_SECRET', ''),
        'redirect_uri' => $googleRedirectUri,
    ],
    'websocket' => [
        'host' => (string) env('WS_HOST', '0.0.0.0'),
        'port' => $wsPort,
        'public_url' => $wsPublicUrl,
        'ipc_host' => (string) env('WS_IPC_HOST', '127.0.0.1'),
        'ipc_port' => (int) env('WS_IPC_PORT', 8081),
        'ipc_secret' => (string) env('WS_IPC_SECRET', 'dee_ipc_secret_replace_in_production'),
    ],
    'webrtc' => [
        'ice_servers' => $iceServers,
    ],
    'retention' => [
        'default_hours' => max(1, (int) env('MESSAGE_RETENTION_HOURS', 72)),
    ],
    'uploads' => [
        'max_image_size' => (int) env('MAX_IMAGE_SIZE', 10 * 1024 * 1024),
        'max_video_size' => (int) env('MAX_VIDEO_SIZE', 50 * 1024 * 1024),
        'max_file_size' => (int) env('MAX_FILE_SIZE', 25 * 1024 * 1024),
        'max_voice_size' => (int) env('MAX_VOICE_SIZE', 15 * 1024 * 1024),
        'max_avatar_size' => (int) env('MAX_AVATAR_SIZE', 5 * 1024 * 1024),
    ],
    'session' => [
        'lifetime' => (int) env('SESSION_LIFETIME', 604800),
        'secure' => (bool) env('SESSION_SECURE', false),
    ],
    'ipinfo' => [
        'token' => trim((string) env('IPINFO_TOKEN', '')),
        'timeout' => max(1, min(15, (int) env('IPINFO_TIMEOUT', 4))),
        'cache_ttl' => max(300, (int) env('IPINFO_CACHE_TTL', 86400)),
        'lite_endpoint' => 'https://api.ipinfo.io/lite',
    ],
    'security' => [
        'trusted_proxies' => array_values(array_filter(array_map(
            static fn (string $v): string => trim($v),
            explode(',', (string) env('TRUSTED_PROXIES', ''))
        ))),
    ],
];
