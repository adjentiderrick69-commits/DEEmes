<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Genuine Google OAuth 2.0 & Google Identity Services (GIS) Server-Side Verification.
 * - Verifies Google ID tokens cryptographically (RS256 against Google's official JWKS certs)
 *   AND checks iss, aud, exp, and email_verified claims.
 * - Supports standard OAuth 2.0 Authorization Code exchange with Google's token endpoint.
 */
final class GoogleAuthService
{
    private const AUTH_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const JWKS_ENDPOINT = 'https://www.googleapis.com/oauth2/v3/certs';
    private const TOKENINFO_ENDPOINT = 'https://oauth2.googleapis.com/tokeninfo';
    private const VALID_ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

    public static function isConfigured(): bool
    {
        $clientId = trim((string) app_config('google.client_id', ''));
        $clientSecret = trim((string) app_config('google.client_secret', ''));
        return $clientId !== '' && $clientSecret !== '';
    }

    public static function isGisConfigured(): bool
    {
        return trim((string) app_config('google.client_id', '')) !== '';
    }

    public static function buildAuthorizationUrl(string $state, string $prompt = 'select_account'): string
    {
        if (!self::isConfigured()) {
            throw new RuntimeException('Google OAuth 2.0 is not configured. Set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in .env.');
        }

        $params = [
            'client_id' => (string) app_config('google.client_id'),
            'redirect_uri' => (string) app_config('google.redirect_uri'),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'access_type' => 'online',
            'prompt' => $prompt,
            'state' => $state,
        ];

        return self::AUTH_ENDPOINT . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges an OAuth 2.0 authorization code for tokens and returns verified Google profile claims.
     */
    public static function exchangeCodeForProfile(string $code): array
    {
        if (!self::isConfigured()) {
            throw new RuntimeException('Google OAuth 2.0 credentials are missing in .env.');
        }

        $postFields = http_build_query([
            'code' => $code,
            'client_id' => (string) app_config('google.client_id'),
            'client_secret' => (string) app_config('google.client_secret'),
            'redirect_uri' => (string) app_config('google.redirect_uri'),
            'grant_type' => 'authorization_code',
        ]);

        $response = self::httpPost(self::TOKEN_ENDPOINT, $postFields);
        if (empty($response['id_token'])) {
            $errDesc = $response['error_description'] ?? $response['error'] ?? 'Failed to retrieve ID token from Google.';
            throw new RuntimeException('Google OAuth token exchange failed: ' . $errDesc);
        }

        return self::verifyIdToken((string) $response['id_token']);
    }

    /**
     * Cryptographically verifies a Google ID Token (JWT RS256) using Google's JWKS keys.
     */
    public static function verifyIdToken(string $idToken): array
    {
        $clientId = trim((string) app_config('google.client_id', ''));
        if ($clientId === '') {
            throw new RuntimeException('GOOGLE_CLIENT_ID is not configured on the server.');
        }

        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed Google ID token.');
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $header = json_decode(SecurityService::base64UrlDecode($headerB64), true);
        $payload = json_decode(SecurityService::base64UrlDecode($payloadB64), true);
        $signature = SecurityService::base64UrlDecode($sigB64);

        if (!is_array($header) || !is_array($payload) || $signature === '') {
            throw new RuntimeException('Unable to decode Google ID token.');
        }

        if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            throw new RuntimeException('Unsupported Google ID token algorithm.');
        }

        // Verify signature with Google JWKS (fallback to tokeninfo verification if JWK PEM conversion unavailable)
        $verifiedSig = self::verifyJwtSignatureWithJwks($headerB64 . '.' . $payloadB64, $signature, (string) $header['kid']);
        if (!$verifiedSig) {
            // Double-check against Google's live tokeninfo endpoint as secondary verification if certs rotated
            $payload = self::verifyViaTokenInfoEndpoint($idToken, $clientId);
        } else {
            self::validateClaims($payload, $clientId);
        }

        $emailVerified = $payload['email_verified'] ?? false;
        if ($emailVerified !== true && $emailVerified !== 'true' && $emailVerified !== 1) {
            throw new RuntimeException('Your Google email address must be verified to sign in.');
        }

        if (empty($payload['sub']) || empty($payload['email'])) {
            throw new RuntimeException('Google account did not return required identity fields.');
        }

        return [
            'google_id' => (string) $payload['sub'],
            'email' => strtolower(trim((string) $payload['email'])),
            'name' => SecurityService::sanitizePlainText((string) ($payload['name'] ?? explode('@', (string) $payload['email'])[0]), 100),
            'picture' => isset($payload['picture']) && filter_var($payload['picture'], FILTER_VALIDATE_URL)
                ? (string) $payload['picture']
                : null,
        ];
    }

    private static function validateClaims(array $payload, string $expectedClientId): void
    {
        $now = time();
        $iss = (string) ($payload['iss'] ?? '');
        if (!in_array($iss, self::VALID_ISSUERS, true)) {
            throw new RuntimeException('Invalid Google token issuer.');
        }
        $aud = (string) ($payload['aud'] ?? '');
        if (!hash_equals($expectedClientId, $aud)) {
            throw new RuntimeException('Google token audience does not match this application.');
        }
        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp < ($now - 60)) {
            throw new RuntimeException('Google ID token has expired.');
        }
        $iat = (int) ($payload['iat'] ?? 0);
        if ($iat > ($now + 300)) {
            throw new RuntimeException('Google ID token issued-at timestamp is invalid.');
        }
    }

    private static function verifyJwtSignatureWithJwks(string $signingInput, string $signature, string $kid): bool
    {
        $jwks = self::fetchGoogleJwks(false);
        $jwk = self::findKeyByKid($jwks, $kid);
        if ($jwk === null) {
            // Refresh JWKS once on cache miss (Google rotates keys periodically)
            $jwks = self::fetchGoogleJwks(true);
            $jwk = self::findKeyByKid($jwks, $kid);
        }
        if ($jwk === null || empty($jwk['n']) || empty($jwk['e'])) {
            return false;
        }

        $pem = self::jwkRsaToPem((string) $jwk['n'], (string) $jwk['e']);
        $pubKey = openssl_pkey_get_public($pem);
        if ($pubKey === false) {
            return false;
        }

        return openssl_verify($signingInput, $signature, $pubKey, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function findKeyByKid(array $jwks, string $kid): ?array
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (($key['kid'] ?? '') === $kid && ($key['kty'] ?? '') === 'RSA') {
                return $key;
            }
        }
        return null;
    }

    private static function fetchGoogleJwks(bool $forceRefresh): array
    {
        $cachePath = app_config('app.storage_path') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'google_jwks.json';
        if (!$forceRefresh && is_file($cachePath) && (time() - filemtime($cachePath)) < 3600) {
            $cached = json_decode((string) file_get_contents($cachePath), true);
            if (is_array($cached) && !empty($cached['keys'])) {
                return $cached;
            }
        }

        $raw = self::httpGet(self::JWKS_ENDPOINT);
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['keys'])) {
            throw new RuntimeException('Failed to fetch Google JWKS public keys.');
        }

        @file_put_contents($cachePath, $raw, LOCK_EX);
        return $decoded;
    }

    private static function verifyViaTokenInfoEndpoint(string $idToken, string $expectedClientId): array
    {
        $url = self::TOKENINFO_ENDPOINT . '?id_token=' . rawurlencode($idToken);
        $raw = self::httpGet($url);
        $payload = json_decode($raw, true);
        if (!is_array($payload) || !empty($payload['error_description']) || !empty($payload['error'])) {
            throw new RuntimeException('Google rejected the ID token signature.');
        }
        self::validateClaims($payload, $expectedClientId);
        return $payload;
    }

    /**
     * Converts RSA JWK modulus (n) and exponent (e) into a standard X.509 PEM public key.
     */
    private static function jwkRsaToPem(string $nB64, string $eB64): string
    {
        $modulus = SecurityService::base64UrlDecode($nB64);
        $exponent = SecurityService::base64UrlDecode($eB64);

        if (ord($modulus[0]) > 0x7f) {
            $modulus = "\x00" . $modulus;
        }
        if (ord($exponent[0]) > 0x7f) {
            $exponent = "\x00" . $exponent;
        }

        $modDer = "\x02" . self::asn1Length(strlen($modulus)) . $modulus;
        $expDer = "\x02" . self::asn1Length(strlen($exponent)) . $exponent;
        $rsaPubKey = "\x30" . self::asn1Length(strlen($modDer . $expDer)) . $modDer . $expDer;

        // BitString wrapper
        $bitString = "\x03" . self::asn1Length(strlen($rsaPubKey) + 1) . "\x00" . $rsaPubKey;
        // AlgorithmIdentifier for rsaEncryption OID 1.2.840.113549.1.1.1 + NULL
        $algoId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $spki = "\x30" . self::asn1Length(strlen($algoId . $bitString)) . $algoId . $bitString;

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function asn1Length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function httpGet(string $url): string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('cURL initialization failed.');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $result = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($result === false || $status >= 500) {
            throw new RuntimeException('Unable to reach Google authentication servers: ' . ($err ?: "HTTP {$status}"));
        }
        return (string) $result;
    }

    private static function httpPost(string $url, string $body): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('cURL initialization failed.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
        ]);
        $result = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($result === false) {
            throw new RuntimeException('Google OAuth request failed: ' . $err);
        }
        $decoded = json_decode((string) $result, true);
        return is_array($decoded) ? $decoded : [];
    }
}
