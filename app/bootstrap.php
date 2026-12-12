<?php
declare(strict_types=1);

/**
 * DEE MESSAGING - Application Bootstrap
 */

if (defined('DEE_BOOTSTRAPPED')) {
    return;
}
define('DEE_BOOTSTRAPPED', true);

require_once __DIR__ . '/config/env.php';
require_once __DIR__ . '/Config/Database.php';
$rootDir = dirname(__DIR__);
loadEnvFile($rootDir . DIRECTORY_SEPARATOR . '.env');

function detect_app_base_path(string $rootDir): string
{
    if (PHP_SAPI === 'cli') {
        return '';
    }

    $scriptFile = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));

    if ($scriptFile !== '' && $scriptName !== '') {
        $realRoot = str_replace('\\', '/', (string) (realpath($rootDir) ?: $rootDir));
        $realScript = str_replace('\\', '/', (string) (realpath($scriptFile) ?: $scriptFile));

        $rootCmp = rtrim(strtolower($realRoot), '/');
        $scriptCmp = strtolower($realScript);

        if (str_starts_with($scriptCmp, $rootCmp . '/')) {
            $relScript = substr($realScript, strlen(rtrim($realRoot, '/')));
            if ($relScript !== '' && str_ends_with(strtolower($scriptName), strtolower($relScript))) {
                $base = substr($scriptName, 0, strlen($scriptName) - strlen($relScript));
                $base = rtrim($base, '/');
                return $base === '' ? '' : '/' . ltrim($base, '/');
            }
        }
    }

    // Fallback using DOCUMENT_ROOT
    $docRoot = str_replace('\\', '/', (string) (realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: ($_SERVER['DOCUMENT_ROOT'] ?? '')));
    $realRoot = str_replace('\\', '/', (string) (realpath($rootDir) ?: $rootDir));
    if ($docRoot !== '' && str_starts_with(strtolower($realRoot), rtrim(strtolower($docRoot), '/') . '/')) {
        $rel = substr($realRoot, strlen(rtrim($docRoot, '/')));
        return rtrim($rel, '/');
    }

    return '';
}

function detect_app_origin(): string
{
    if (PHP_SAPI === 'cli') {
        return 'http://localhost';
    }
    $scheme = is_https() ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return "{$scheme}://{$host}";
}

$GLOBALS['DEE_DETECTED_BASE_PATH'] = detect_app_base_path($rootDir);
$GLOBALS['DEE_CONFIG'] = require __DIR__ . '/config/config.php';

date_default_timezone_set($GLOBALS['DEE_CONFIG']['app']['timezone'] ?? 'UTC');

if ($GLOBALS['DEE_CONFIG']['app']['debug']) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    $logDir = $rootDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0755, true);
    }
    ini_set('error_log', $logDir . DIRECTORY_SEPARATOR . 'php_error.log');
}

// Lightweight PSR-4 Autoloader for App\*
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $parts = explode('\\', $relative);
    $fileName = array_pop($parts) . '.php';
    $dirParts = array_map('strtolower', $parts);

    $path = __DIR__ . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $dirParts) . DIRECTORY_SEPARATOR . $fileName;
    if (is_file($path)) {
        require_once $path;
    }
});

function app_config(?string $key = null, mixed $default = null): mixed
{
    $cfg = $GLOBALS['DEE_CONFIG'] ?? [];
    if ($key === null) {
        return $cfg;
    }
    $segments = explode('.', $key);
    $current = $cfg;
    foreach ($segments as $segment) {
        if (!is_array($current) || !array_key_exists($segment, $current)) {
            return $default;
        }
        $current = $current[$segment];
    }
    return $current;
}

function app_url(string $path = ''): string
{
    $base = rtrim((string) app_config('app.base_path', ''), '/');
    $clean = '/' . ltrim($path, '/');
    return ($base !== '' ? $base : '') . ($path === '' ? '/' : $clean);
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return ((int) ($_SERVER['SERVER_PORT'] ?? 80)) === 443;
}

function start_secure_session(): void
{
    if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $lifetime = (int) app_config('session.lifetime', 604800);
    $secure = (bool) app_config('session.secure', false) || is_https();

    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.gc_maxlifetime', (string) $lifetime);

    session_name('DEE_SESSID');
    session_set_cookie_params([
        'lifetime' => $lifetime,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function send_security_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=(self)');
}

function json_response(array $data, int $status = 200): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function ip_matches_cidr(string $ip, string $range): bool
{
    $range = trim($range);
    if ($range === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    if (!str_contains($range, '/')) {
        return @inet_pton($ip) === @inet_pton($range);
    }

    [$subnet, $prefixStr] = explode('/', $range, 2);
    if (!ctype_digit($prefixStr) || filter_var($subnet, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    $ipBin = @inet_pton($ip);
    $subnetBin = @inet_pton($subnet);
    if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
        return false;
    }

    $maxBits = strlen($ipBin) * 8;
    $prefix = (int) $prefixStr;
    if ($prefix < 0 || $prefix > $maxBits) {
        return false;
    }

    $fullBytes = intdiv($prefix, 8);
    $remBits = $prefix % 8;

    if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
        return false;
    }

    if ($remBits > 0) {
        $mask = (0xFF << (8 - $remBits)) & 0xFF;
        if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
            return false;
        }
    }

    return true;
}

function is_trusted_proxy(string $remoteAddr): bool
{
    $trusted = app_config('security.trusted_proxies', []);
    if (!is_array($trusted) || empty($trusted)) {
        return false;
    }
    foreach ($trusted as $cidr) {
        if (is_string($cidr) && ip_matches_cidr($remoteAddr, $cidr)) {
            return true;
        }
    }
    return false;
}

/**
 * Resolve the client IP address securely.
 * Forwarded headers (CF-Connecting-IP, X-Forwarded-For, X-Real-IP) are ONLY trusted
 * when REMOTE_ADDR belongs to the configured TRUSTED_PROXIES list.
 */
function get_client_ip(): string
{
    $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
        return '0.0.0.0';
    }

    if (!is_trusted_proxy($remoteAddr)) {
        return $remoteAddr;
    }

    // Cloudflare Connecting IP (only when request arrived from a trusted proxy)
    $cfIp = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) !== false) {
        return $cfIp;
    }

    // X-Forwarded-For: walk right-to-left skipping trusted proxy hops
    $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($xff !== '') {
        $hops = array_values(array_filter(array_map('trim', explode(',', $xff))));
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            $candidate = $hops[$i];
            if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            if (!is_trusted_proxy($candidate)) {
                return $candidate;
            }
        }
        // Fallback to leftmost valid IP if every hop was trusted
        foreach ($hops as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                return $candidate;
            }
        }
    }

    // X-Real-IP (only when request arrived from a trusted proxy)
    $realIp = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
    if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP) !== false) {
        return $realIp;
    }

    return $remoteAddr;
}

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
