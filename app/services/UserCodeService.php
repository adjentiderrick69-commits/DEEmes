<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Generates and validates unique, case-sensitive 5-character alphanumeric User IDs.
 * Alphabet: A-Z, a-z, 0-9 (62^5 = 916,132,832 possible unique codes).
 */
final class UserCodeService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    private const CODE_LENGTH = 5;

    public static function generateUniqueCode(PDO $pdo, int $maxAttempts = 30): string
    {
        $alphabetLen = strlen(self::ALPHABET);
        $stmt = $pdo->prepare('SELECT 1 FROM users WHERE BINARY user_code = :code LIMIT 1');

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, $alphabetLen - 1)];
            }

            $stmt->execute(['code' => $code]);
            if ($stmt->fetchColumn() === false) {
                return $code;
            }
        }

        throw new RuntimeException('Unable to generate a unique 5-character User ID. Please try again.');
    }

    public static function isValidFormat(string $code): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9]{5}$/', $code);
    }
}
