<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Config\Database;

final class RateLimitMiddleware
{
    public static function enforce(string $bucket, int $maxHits, int $windowSeconds, ?string $identifier = null): void
    {
        $id = $identifier ?? get_client_ip();
        $key = hash('sha256', $bucket . '|' . $id);
        $now = time();

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare('SELECT hits, window_start FROM rate_limits WHERE rate_key = :k LIMIT 1');
            $stmt->execute(['k' => $key]);
            $row = $stmt->fetch();

            if (!$row || ($now - (int) $row['window_start']) >= $windowSeconds) {
                $up = $pdo->prepare(
                    'INSERT INTO rate_limits (rate_key, hits, window_start) VALUES (:k, 1, :ws)
                     ON DUPLICATE KEY UPDATE hits = 1, window_start = VALUES(window_start)'
                );
                $up->execute(['k' => $key, 'ws' => $now]);
                return;
            }

            if ((int) $row['hits'] >= $maxHits) {
                $retryAfter = max(1, $windowSeconds - ($now - (int) $row['window_start']));
                header('Retry-After: ' . $retryAfter);
                json_response([
                    'ok' => false,
                    'error' => "Too many requests. Please try again in {$retryAfter} seconds.",
                    'retry_after' => $retryAfter,
                ], 429);
            }

            $pdo->prepare('UPDATE rate_limits SET hits = hits + 1 WHERE rate_key = :k')->execute(['k' => $key]);
        } catch (\Throwable) {
            // Do not crash normal requests if rate_limits table is momentarily unreachable
        }
    }
}
