<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Server-side Chat Lock PIN setup, verification, rate-limited lockout, and recovery service.
 */
final class ChatLockService
{
    private const UNLOCK_TTL_SECONDS = 900; // Auto-relock after 15 minutes of inactivity
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCKOUT_SECONDS = 300; // 5 minute cooldown after 5 wrong PINs

    public static function isUnlockedInSession(): bool
    {
        $until = (int) ($_SESSION['chat_lock_unlocked_until'] ?? 0);
        if ($until > time()) {
            // Sliding expiration on active usage
            $_SESSION['chat_lock_unlocked_until'] = time() + self::UNLOCK_TTL_SECONDS;
            return true;
        }
        unset($_SESSION['chat_lock_unlocked_until']);
        return false;
    }

    public static function relockSession(): void
    {
        unset($_SESSION['chat_lock_unlocked_until']);
    }

    public static function hasPinConfigured(PDO $pdo, int $userId): bool
    {
        $stmt = $pdo->prepare('SELECT chat_lock_enabled, chat_lock_pin_hash FROM user_profiles WHERE user_id = :uid LIMIT 1');
        $stmt->execute(['uid' => $userId]);
        $row = $stmt->fetch();
        return $row && (int) $row['chat_lock_enabled'] === 1 && !empty($row['chat_lock_pin_hash']);
    }

    /**
     * Sets up or updates a user's Chat Lock PIN (4-8 digits/chars) and returns a one-time Recovery Code.
     */
    public static function setupPin(PDO $pdo, int $userId, string $pin, ?string $currentPin = null, bool $bypassCurrentViaRecovery = false): string
    {
        $pin = trim($pin);
        if (!preg_match('/^[0-9A-Za-z]{4,12}$/', $pin)) {
            throw new RuntimeException('Chat Lock PIN must be 4 to 12 alphanumeric characters (e.g., 4-6 digits).');
        }

        $stmt = $pdo->prepare('SELECT chat_lock_enabled, chat_lock_pin_hash FROM user_profiles WHERE user_id = :uid LIMIT 1');
        $stmt->execute(['uid' => $userId]);
        $row = $stmt->fetch();

        if ($row && (int) $row['chat_lock_enabled'] === 1 && !empty($row['chat_lock_pin_hash']) && !$bypassCurrentViaRecovery) {
            if ($currentPin === null || !SecurityService::verifyPassword($currentPin, (string) $row['chat_lock_pin_hash'])) {
                throw new RuntimeException('Current Chat Lock PIN is incorrect.');
            }
        }

        // Generate human-readable one-time recovery code (e.g., DEE-XXXX-XXXX-XXXX)
        $rawRecovery = strtoupper(
            'DEE-' .
            bin2hex(random_bytes(2)) . '-' .
            bin2hex(random_bytes(2)) . '-' .
            bin2hex(random_bytes(2))
        );

        $pinHash = SecurityService::hashPassword($pin);
        $recoveryHash = SecurityService::hashPassword($rawRecovery);

        $pdo->prepare(
            'UPDATE user_profiles
             SET chat_lock_enabled = 1,
                 chat_lock_pin_hash = :ph,
                 chat_lock_recovery_hash = :rh,
                 chat_lock_failed_attempts = 0,
                 chat_lock_locked_until = NULL
             WHERE user_id = :uid'
        )->execute([
            'ph' => $pinHash,
            'rh' => $recoveryHash,
            'uid' => $userId,
        ]);

        $_SESSION['chat_lock_unlocked_until'] = time() + self::UNLOCK_TTL_SECONDS;
        return $rawRecovery;
    }

    public static function verifyAndUnlock(PDO $pdo, int $userId, string $pin): bool
    {
        $stmt = $pdo->prepare(
            'SELECT chat_lock_enabled, chat_lock_pin_hash, chat_lock_failed_attempts, chat_lock_locked_until
             FROM user_profiles WHERE user_id = :uid LIMIT 1'
        );
        $stmt->execute(['uid' => $userId]);
        $row = $stmt->fetch();

        if (!$row || (int) $row['chat_lock_enabled'] !== 1 || empty($row['chat_lock_pin_hash'])) {
            throw new RuntimeException('Chat Lock PIN is not configured yet.');
        }

        if (!empty($row['chat_lock_locked_until']) && strtotime((string) $row['chat_lock_locked_until']) > time()) {
            $wait = strtotime((string) $row['chat_lock_locked_until']) - time();
            throw new RuntimeException("Too many incorrect PIN attempts. Try again in {$wait} seconds or use recovery.");
        }

        if (!SecurityService::verifyPassword(trim($pin), (string) $row['chat_lock_pin_hash'])) {
            $attempts = ((int) $row['chat_lock_failed_attempts']) + 1;
            $lockedUntil = $attempts >= self::MAX_FAILED_ATTEMPTS
                ? date('Y-m-d H:i:s', time() + self::LOCKOUT_SECONDS)
                : null;

            $pdo->prepare(
                'UPDATE user_profiles SET chat_lock_failed_attempts = :att, chat_lock_locked_until = :lu WHERE user_id = :uid'
            )->execute(['att' => $attempts, 'lu' => $lockedUntil, 'uid' => $userId]);

            $remaining = max(0, self::MAX_FAILED_ATTEMPTS - $attempts);
            if ($remaining === 0) {
                throw new RuntimeException('Too many failed PIN attempts. Locked chats are temporarily frozen for 5 minutes.');
            }
            throw new RuntimeException("Incorrect PIN. {$remaining} attempt(s) remaining.");
        }

        $pdo->prepare('UPDATE user_profiles SET chat_lock_failed_attempts = 0, chat_lock_locked_until = NULL WHERE user_id = :uid')
            ->execute(['uid' => $userId]);

        $_SESSION['chat_lock_unlocked_until'] = time() + self::UNLOCK_TTL_SECONDS;
        return true;
    }

    /**
     * Secure recovery via either one-time Recovery Code OR fresh Google OAuth re-verification.
     */
    public static function recoverAndResetPin(PDO $pdo, int $userId, string $newPin, ?string $recoveryCode = null): string
    {
        $googleVerifiedUntil = (int) ($_SESSION['chat_lock_recovery_verified_until'] ?? 0);
        $verifiedByGoogle = $googleVerifiedUntil > time();

        if (!$verifiedByGoogle) {
            $recoveryCode = strtoupper(trim((string) $recoveryCode));
            if ($recoveryCode === '') {
                throw new RuntimeException('Provide your Recovery Code or re-authenticate with Google to reset Chat Lock.');
            }
            $stmt = $pdo->prepare('SELECT chat_lock_recovery_hash FROM user_profiles WHERE user_id = :uid LIMIT 1');
            $stmt->execute(['uid' => $userId]);
            $hash = (string) ($stmt->fetchColumn() ?: '');
            if ($hash === '' || !SecurityService::verifyPassword($recoveryCode, $hash)) {
                throw new RuntimeException('Invalid recovery code.');
            }
        }

        unset($_SESSION['chat_lock_recovery_verified_until']);
        return self::setupPin($pdo, $userId, $newPin, null, true);
    }
}
