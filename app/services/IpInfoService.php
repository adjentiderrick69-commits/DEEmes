<?php
declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Backend IPinfo Lite API client with MySQL response caching and graceful failure handling.
 *
 * Uses https://api.ipinfo.io/lite/{IP}?token={TOKEN} strictly from the PHP backend.
 * Provides approximate country-level and network (ASN/organization) metadata only.
 * Never exposes the API token to browsers, API responses, or logs, and never blocks sign-in.
 */
final class IpInfoService
{
    private const PLACEHOLDER_TOKEN = 'PASTE_MY_EXISTING_IPINFO_TOKEN_HERE';

    public static function isConfigured(): bool
    {
        $token = trim((string) app_config('ipinfo.token', ''));
        return $token !== '' && $token !== self::PLACEHOLDER_TOKEN;
    }

    public static function isValidIp(string $ip): bool
    {
        return filter_var(trim($ip), FILTER_VALIDATE_IP) !== false;
    }

    public static function isPublicIp(string $ip): bool
    {
        return filter_var(
            trim($ip),
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * Look up approximate country/network metadata for an IP address.
     * Uses persistent MySQL cache (`ip_location_cache`) to prevent duplicate API calls.
     */
    public static function lookup(PDO $pdo, string $ip): array
    {
        $ip = trim($ip);
        if (!self::isValidIp($ip)) {
            return self::emptyResult($ip, 'failed');
        }

        if (!self::isPublicIp($ip)) {
            return self::emptyResult($ip, 'private_ip');
        }

        // 1. Check backend cache first
        $cached = self::getCached($pdo, $ip);
        if ($cached !== null) {
            return $cached;
        }

        // 2. Ensure IPinfo token is configured
        if (!self::isConfigured()) {
            return self::emptyResult($ip, 'not_configured');
        }

        // 3. Query IPinfo Lite API securely over HTTPS
        $result = self::fetchFromIpInfoLite($ip);

        // 4. Persist cache (full TTL for successful lookups, short 5-min TTL for transient errors/rate limits)
        $ttl = $result['lookup_status'] === 'ok'
            ? max(300, (int) app_config('ipinfo.cache_ttl', 86400))
            : 300;
        self::storeCache($pdo, $ip, $result, $ttl);

        return $result;
    }

    /**
     * Record a sign-in approximate location entry and update the device's latest location columns.
     * Wrapped defensively so any geolocation failure never interrupts user login.
     */
    public static function recordLoginLocation(
        PDO $pdo,
        int $userId,
        int $deviceId,
        int $sessionId,
        string $ipAddress
    ): ?array {
        try {
            $ipAddress = self::isValidIp($ipAddress) ? trim($ipAddress) : '0.0.0.0';
            $loc = self::lookup($pdo, $ipAddress);

            // Insert login location history entry (one row per successful sign-in)
            $ins = $pdo->prepare(
                'INSERT INTO device_login_locations
                    (user_id, device_id, session_id, ip_address, country, country_code, continent, continent_code, asn, as_name, as_domain, lookup_status, login_at, last_seen_at)
                 VALUES
                    (:uid, :did, :sid, :ip, :country, :cc, :cont, :contc, :asn, :as_name, :as_domain, :status, NOW(), NOW())'
            );
            $ins->execute([
                'uid' => $userId,
                'did' => $deviceId > 0 ? $deviceId : null,
                'sid' => $sessionId > 0 ? $sessionId : null,
                'ip' => $ipAddress,
                'country' => $loc['country'],
                'cc' => $loc['country_code'],
                'cont' => $loc['continent'],
                'contc' => $loc['continent_code'],
                'asn' => $loc['asn'],
                'as_name' => $loc['as_name'],
                'as_domain' => $loc['as_domain'],
                'status' => $loc['lookup_status'],
            ]);

            // Update latest approximate location on the device record when data is available
            if ($deviceId > 0 && $loc['lookup_status'] === 'ok') {
                $upd = $pdo->prepare(
                    'UPDATE devices
                     SET country = :country,
                         country_code = :cc,
                         continent = :cont,
                         continent_code = :contc,
                         asn = :asn,
                         as_name = :as_name,
                         as_domain = :as_domain,
                         location_updated_at = NOW()
                     WHERE id = :did'
                );
                $upd->execute([
                    'country' => $loc['country'],
                    'cc' => $loc['country_code'],
                    'cont' => $loc['continent'],
                    'contc' => $loc['continent_code'],
                    'asn' => $loc['asn'],
                    'as_name' => $loc['as_name'],
                    'as_domain' => $loc['as_domain'],
                    'did' => $deviceId,
                ]);
            }

            return $loc;
        } catch (\Throwable $e) {
            error_log('[IpInfoService] Non-fatal location record error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Update last_seen_at on the existing login-location row for an active session
     * without inserting duplicates or querying IPinfo on page refreshes.
     */
    public static function touchSessionLastSeen(PDO $pdo, int $sessionId): void
    {
        if ($sessionId <= 0) {
            return;
        }
        try {
            $pdo->prepare('UPDATE device_login_locations SET last_seen_at = NOW() WHERE session_id = :sid')
                ->execute(['sid' => $sessionId]);
        } catch (\Throwable) {
            // Non-fatal: never interrupt normal session validation
        }
    }

    private static function fetchFromIpInfoLite(string $ip): array
    {
        if (!function_exists('curl_init')) {
            error_log('[IpInfoService] PHP cURL extension is unavailable.');
            return self::emptyResult($ip, 'failed');
        }

        $token = trim((string) app_config('ipinfo.token', ''));
        $baseUrl = rtrim((string) app_config('ipinfo.lite_endpoint', 'https://api.ipinfo.io/lite'), '/');
        $timeout = max(1, min(15, (int) app_config('ipinfo.timeout', 4)));

        $url = $baseUrl . '/' . rawurlencode($ip) . '?token=' . rawurlencode($token);

        $ch = curl_init($url);
        if ($ch === false) {
            return self::emptyResult($ip, 'failed');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'User-Agent: DEE-MESSAGING-Security/1.0',
            ],
        ]);

        $raw = curl_exec($ch);
        $curlErrno = curl_errno($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $curlErrno !== 0) {
            // Never log $url because it contains the API token
            error_log("[IpInfoService] Request failed for IP {$ip} (cURL errno {$curlErrno}).");
            return self::emptyResult($ip, 'failed');
        }

        if ($httpCode === 429) {
            error_log("[IpInfoService] Rate limited (HTTP 429) for IP {$ip}.");
            return self::emptyResult($ip, 'rate_limited');
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            error_log("[IpInfoService] Unexpected HTTP {$httpCode} for IP {$ip}.");
            return self::emptyResult($ip, 'failed');
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            error_log("[IpInfoService] Invalid JSON response for IP {$ip}.");
            return self::emptyResult($ip, 'failed');
        }

        if (!empty($decoded['bogon'])) {
            return self::emptyResult($ip, 'private_ip');
        }

        $countryCode = self::cleanUpper($decoded['country_code'] ?? null, 8);
        $country = self::cleanString($decoded['country'] ?? null, 100);
        $continentCode = self::cleanUpper($decoded['continent_code'] ?? null, 8);
        $continent = self::cleanString($decoded['continent'] ?? null, 64);
        $asn = self::cleanUpper($decoded['asn'] ?? null, 32);
        $asName = self::cleanString($decoded['as_name'] ?? ($decoded['org'] ?? null), 200);
        $asDomain = self::cleanString($decoded['as_domain'] ?? null, 150);

        // If org field contains "AS15169 Google LLC" and asn was absent, parse gracefully
        if ($asn === null && $asName !== null && preg_match('/^(AS\d+)\s+(.+)$/i', $asName, $m)) {
            $asn = strtoupper($m[1]);
            $asName = mb_substr(trim($m[2]), 0, 200);
        }

        if ($country === null && $countryCode === null && $asn === null && $asName === null) {
            return self::emptyResult($ip, 'failed');
        }

        return [
            'ip_address' => $ip,
            'country' => $country,
            'country_code' => $countryCode,
            'continent' => $continent,
            'continent_code' => $continentCode,
            'asn' => $asn,
            'as_name' => $asName,
            'as_domain' => $asDomain,
            'lookup_status' => 'ok',
            'from_cache' => false,
        ];
    }

    private static function getCached(PDO $pdo, string $ip): ?array
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT ip_address, country, country_code, continent, continent_code, asn, as_name, as_domain, lookup_status
                 FROM ip_location_cache
                 WHERE ip_address = :ip AND expires_at > NOW()
                 LIMIT 1'
            );
            $stmt->execute(['ip' => $ip]);
            $row = $stmt->fetch();
            if (!$row) {
                return null;
            }
            return [
                'ip_address' => (string) $row['ip_address'],
                'country' => $row['country'] !== null ? (string) $row['country'] : null,
                'country_code' => $row['country_code'] !== null ? (string) $row['country_code'] : null,
                'continent' => $row['continent'] !== null ? (string) $row['continent'] : null,
                'continent_code' => $row['continent_code'] !== null ? (string) $row['continent_code'] : null,
                'asn' => $row['asn'] !== null ? (string) $row['asn'] : null,
                'as_name' => $row['as_name'] !== null ? (string) $row['as_name'] : null,
                'as_domain' => $row['as_domain'] !== null ? (string) $row['as_domain'] : null,
                'lookup_status' => (string) $row['lookup_status'],
                'from_cache' => true,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private static function storeCache(PDO $pdo, string $ip, array $result, int $ttlSeconds): void
    {
        $status = in_array($result['lookup_status'], ['ok', 'private_ip', 'rate_limited', 'failed'], true)
            ? $result['lookup_status']
            : 'failed';
        $expiresAt = date('Y-m-d H:i:s', time() + max(60, $ttlSeconds));

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO ip_location_cache
                    (ip_address, country, country_code, continent, continent_code, asn, as_name, as_domain, lookup_status, fetched_at, expires_at)
                 VALUES
                    (:ip, :country, :cc, :cont, :contc, :asn, :as_name, :as_domain, :status, NOW(), :exp)
                 ON DUPLICATE KEY UPDATE
                    country = VALUES(country),
                    country_code = VALUES(country_code),
                    continent = VALUES(continent),
                    continent_code = VALUES(continent_code),
                    asn = VALUES(asn),
                    as_name = VALUES(as_name),
                    as_domain = VALUES(as_domain),
                    lookup_status = VALUES(lookup_status),
                    fetched_at = NOW(),
                    expires_at = VALUES(expires_at)'
            );
            $stmt->execute([
                'ip' => $ip,
                'country' => $result['country'],
                'cc' => $result['country_code'],
                'cont' => $result['continent'],
                'contc' => $result['continent_code'],
                'asn' => $result['asn'],
                'as_name' => $result['as_name'],
                'as_domain' => $result['as_domain'],
                'status' => $status,
                'exp' => $expiresAt,
            ]);
        } catch (\Throwable) {
            // Non-fatal cache write error
        }
    }

    private static function emptyResult(string $ip, string $status): array
    {
        return [
            'ip_address' => $ip,
            'country' => null,
            'country_code' => null,
            'continent' => null,
            'continent_code' => null,
            'asn' => null,
            'as_name' => null,
            'as_domain' => null,
            'lookup_status' => $status,
            'from_cache' => false,
        ];
    }

    private static function cleanString(mixed $val, int $maxLen): ?string
    {
        if (!is_string($val)) {
            return null;
        }
        $clean = SecurityService::sanitizePlainText($val, $maxLen);
        return $clean !== '' ? $clean : null;
    }

    private static function cleanUpper(mixed $val, int $maxLen): ?string
    {
        $clean = self::cleanString($val, $maxLen);
        return $clean !== null ? strtoupper($clean) : null;
    }
}
