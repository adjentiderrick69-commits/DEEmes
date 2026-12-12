<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Lightweight localhost TCP IPC bridge allowing PHP HTTP controllers and cron jobs
 * to push real-time events immediately into the running PHP WebSocket server.
 */
final class WebSocketBridge
{
    /**
     * Push a JSON event to one or more target user IDs via the WebSocket server's IPC port.
     */
    public static function publish(array $userIds, array $payload): bool
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if (empty($userIds)) {
            return false;
        }

        $host = (string) app_config('websocket.ipc_host', '127.0.0.1');
        $port = (int) app_config('websocket.ipc_port', 8081);
        $secret = (string) app_config('websocket.ipc_secret', '');

        $envelope = json_encode([
            'secret' => $secret,
            'target_user_ids' => $userIds,
            'payload' => $payload,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($envelope === false) {
            return false;
        }

        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 0.35);
        if (!is_resource($socket)) {
            return false;
        }

        stream_set_timeout($socket, 0, 350000);
        @fwrite($socket, $envelope . "\n");
        @fclose($socket);
        return true;
    }

    /**
     * Force-disconnect a revoked session or banned user from the WebSocket server.
     */
    public static function forceDisconnect(int $userId, ?int $sessionId = null, string $reason = 'Session ended'): bool
    {
        return self::publish([$userId], [
            'type' => 'force_disconnect',
            'session_id' => $sessionId,
            'reason' => $reason,
        ]);
    }
}
