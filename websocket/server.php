<?php
declare(strict_types=1);

/**
 * DEE MESSAGING - Pure PHP 8.2 RFC 6455 WebSocket & WebRTC Signaling Server
 *
 * Run via CLI:
 *   php websocket/server.php
 *
 * Features:
 * - RFC 6455 compliant WebSocket framing (text, ping/pong, close, extended payload lengths)
 * - Database-verified token authentication (checks session revocation, user status, device bans)
 * - Multi-tab/multi-device online presence & graceful disconnect / heartbeat timeout detection
 * - Real-time typing indicators & message delivery receipts
 * - Full WebRTC Voice & Video call signaling (offer, answer, ICE candidates, accept/reject/end/media state)
 * - Localhost TCP IPC bridge for instant PHP REST API & Cron job broadcasts
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

set_time_limit(0);
error_reporting(E_ALL);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Config\Database;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\SecurityService;

final class DeeWebSocketServer
{
    private const WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    private const HEARTBEAT_TIMEOUT = 65;

    /** @var resource */
    private $wsServer;
    /** @var resource */
    private $ipcServer;

    /** @var array<int, array<string, mixed>> */
    private array $clients = [];
    /** @var array<int, resource> */
    private array $ipcClients = [];
    /** @var array<int, string> */
    private array $ipcBuffers = [];
    /** @var array<int, array<int, bool>> user_id => [client_id => true] */
    private array $userClients = [];
    /** @var array<int, string> user_id => active call_uuid */
    private array $activeUserCalls = [];

    private string $ipcSecret;
    private int $lastHousekeeping = 0;

    public function __construct()
    {
        $wsHost = (string) app_config('websocket.host', '0.0.0.0');
        $wsPort = (int) app_config('websocket.port', 8080);
        $ipcHost = (string) app_config('websocket.ipc_host', '127.0.0.1');
        $ipcPort = (int) app_config('websocket.ipc_port', 8081);
        $this->ipcSecret = (string) app_config('websocket.ipc_secret', '');

        $wsServer = @stream_socket_server("tcp://{$wsHost}:{$wsPort}", $errno, $errstr);
        if (!is_resource($wsServer)) {
            throw new RuntimeException("Failed to start WebSocket server on {$wsHost}:{$wsPort}: {$errstr} ({$errno})");
        }
        stream_set_blocking($wsServer, false);
        $this->wsServer = $wsServer;

        $ipcServer = @stream_socket_server("tcp://{$ipcHost}:{$ipcPort}", $ipcErrno, $ipcErrstr);
        if (!is_resource($ipcServer)) {
            throw new RuntimeException("Failed to start IPC bridge on {$ipcHost}:{$ipcPort}: {$ipcErrstr} ({$ipcErrno})");
        }
        stream_set_blocking($ipcServer, false);
        $this->ipcServer = $ipcServer;

        // Reset stale online flags on server startup
        try {
            $this->db()->exec('UPDATE users SET is_online = 0 WHERE is_online = 1');
        } catch (\Throwable $e) {
            $this->log('Startup DB note: ' . $e->getMessage());
        }

        $this->log("DEE MESSAGING WebSocket server listening on ws://{$wsHost}:{$wsPort}");
        $this->log("Internal IPC bridge listening on tcp://{$ipcHost}:{$ipcPort}");
    }

    public function run(): void
    {
        while (true) {
            $read = [$this->wsServer, $this->ipcServer];
            foreach ($this->clients as $client) {
                $read[] = $client['socket'];
            }
            foreach ($this->ipcClients as $ipcSock) {
                $read[] = $ipcSock;
            }

            $write = null;
            $except = null;
            $changed = @stream_select($read, $write, $except, 1, 0);

            if ($changed === false) {
                usleep(50000);
                continue;
            }

            if ($changed > 0) {
                foreach ($read as $sock) {
                    if ($sock === $this->wsServer) {
                        $this->acceptWsClient();
                    } elseif ($sock === $this->ipcServer) {
                        $this->acceptIpcClient();
                    } else {
                        $id = (int) $sock;
                        if (isset($this->clients[$id])) {
                            $this->readWsClient($id);
                        } elseif (isset($this->ipcClients[$id])) {
                            $this->readIpcClient($id);
                        }
                    }
                }
            }

            if ((time() - $this->lastHousekeeping) >= 15) {
                $this->runHousekeeping();
                $this->lastHousekeeping = time();
            }
        }
    }

    private function db(): \PDO
    {
        try {
            $pdo = Database::getConnection();
            $pdo->query('SELECT 1');
            return $pdo;
        } catch (\Throwable) {
            Database::resetConnection();
            return Database::getConnection();
        }
    }

    private function acceptWsClient(): void
    {
        $conn = @stream_socket_accept($this->wsServer, 0);
        if (!is_resource($conn)) {
            return;
        }
        stream_set_blocking($conn, false);
        $id = (int) $conn;
        $this->clients[$id] = [
            'id' => $id,
            'socket' => $conn,
            'handshake' => false,
            'buffer' => '',
            'user_id' => null,
            'session_id' => null,
            'last_seen' => time(),
        ];
    }

    private function acceptIpcClient(): void
    {
        $conn = @stream_socket_accept($this->ipcServer, 0);
        if (!is_resource($conn)) {
            return;
        }
        stream_set_blocking($conn, false);
        $id = (int) $conn;
        $this->ipcClients[$id] = $conn;
        $this->ipcBuffers[$id] = '';
    }

    private function readIpcClient(int $id): void
    {
        $sock = $this->ipcClients[$id];
        $chunk = @fread($sock, 65536);
        if ($chunk === '' || $chunk === false) {
            if (feof($sock) || $chunk === false) {
                $this->processIpcBuffer($id, true);
                @fclose($sock);
                unset($this->ipcClients[$id], $this->ipcBuffers[$id]);
            }
            return;
        }

        $this->ipcBuffers[$id] .= $chunk;
        $this->processIpcBuffer($id, false);
    }

    private function processIpcBuffer(int $id, bool $flushAll): void
    {
        $buf = $this->ipcBuffers[$id] ?? '';
        while (($pos = strpos($buf, "\n")) !== false) {
            $line = trim(substr($buf, 0, $pos));
            $buf = substr($buf, $pos + 1);
            if ($line !== '') {
                $this->handleIpcLine($line);
            }
        }
        if ($flushAll && trim($buf) !== '') {
            $this->handleIpcLine(trim($buf));
            $buf = '';
        }
        $this->ipcBuffers[$id] = $buf;
    }

    private function handleIpcLine(string $line): void
    {
        $data = json_decode($line, true);
        if (!is_array($data)) {
            return;
        }
        $secret = (string) ($data['secret'] ?? '');
        if ($this->ipcSecret !== '' && !hash_equals($this->ipcSecret, $secret)) {
            $this->log('Rejected unauthorized IPC push.');
            return;
        }

        $targets = $data['target_user_ids'] ?? [];
        $payload = $data['payload'] ?? null;
        if (!is_array($targets) || !is_array($payload)) {
            return;
        }

        if (($payload['type'] ?? '') === 'force_disconnect') {
            $targetSessionId = isset($payload['session_id']) ? (int) $payload['session_id'] : null;
            foreach ($targets as $uid) {
                $uid = (int) $uid;
                foreach (array_keys($this->userClients[$uid] ?? []) as $cid) {
                    $c = $this->clients[$cid] ?? null;
                    if (!$c) {
                        continue;
                    }
                    if ($targetSessionId === null || (int) $c['session_id'] === $targetSessionId) {
                        $this->sendJson($cid, $payload);
                        $this->disconnectClient($cid);
                    }
                }
            }
            return;
        }

        foreach ($targets as $uid) {
            $this->sendToUser((int) $uid, $payload);
        }
    }

    private function readWsClient(int $id): void
    {
        $client = &$this->clients[$id];
        $chunk = @fread($client['socket'], 65536);

        if ($chunk === '' || $chunk === false) {
            if (feof($client['socket']) || $chunk === false) {
                $this->disconnectClient($id);
            }
            return;
        }

        $client['last_seen'] = time();
        $client['buffer'] .= $chunk;

        if (!$client['handshake']) {
            $headerEnd = strpos($client['buffer'], "\r\n\r\n");
            if ($headerEnd === false) {
                if (strlen($client['buffer']) > 16384) {
                    $this->disconnectClient($id);
                }
                return;
            }
            $headersRaw = substr($client['buffer'], 0, $headerEnd);
            $client['buffer'] = substr($client['buffer'], $headerEnd + 4);

            if (!$this->performHandshake($id, $headersRaw)) {
                $this->disconnectClient($id);
                return;
            }
            $client['handshake'] = true;
        }

        while (isset($this->clients[$id])) {
            $frame = $this->decodeFrame($this->clients[$id]['buffer']);
            if ($frame === null) {
                break;
            }
            if ($frame['opcode'] === 0x8) {
                // Close frame
                $this->disconnectClient($id);
                return;
            }
            if ($frame['opcode'] === 0x9) {
                // Ping -> Pong
                $this->sendRawFrame($id, $frame['payload'], 0xA);
                continue;
            }
            if ($frame['opcode'] === 0xA) {
                // Pong
                continue;
            }
            if ($frame['opcode'] === 0x1) {
                $this->handleClientMessage($id, $frame['payload']);
            }
        }
    }

    private function performHandshake(int $id, string $headersRaw): bool
    {
        if (!preg_match('/Sec-WebSocket-Key:\s*(.+)\r\n/i', $headersRaw . "\r\n", $matches)) {
            return false;
        }
        $key = trim($matches[1]);
        $accept = base64_encode(sha1($key . self::WS_GUID, true));

        $response = "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: {$accept}\r\n\r\n";

        return @fwrite($this->clients[$id]['socket'], $response) !== false;
    }

    private function handleClientMessage(int $id, string $rawPayload): void
    {
        $data = json_decode($rawPayload, true);
        if (!is_array($data) || empty($data['type'])) {
            return;
        }

        $type = (string) $data['type'];

        if ($type === 'ping') {
            $this->sendJson($id, ['type' => 'pong', 'ts' => time()]);
            return;
        }

        if ($type === 'auth') {
            $this->authenticateClient($id, (string) ($data['token'] ?? ''));
            return;
        }

        $userId = $this->clients[$id]['user_id'] ?? null;
        if ($userId === null) {
            $this->sendJson($id, ['type' => 'error', 'error' => 'Not authenticated.']);
            return;
        }

        try {
            match ($type) {
                'typing_start' => $this->handleTyping($userId, (int) ($data['conversation_id'] ?? 0), true),
                'typing_stop' => $this->handleTyping($userId, (int) ($data['conversation_id'] ?? 0), false),
                'message_delivered' => $this->handleMessageDelivered($userId, (int) ($data['message_id'] ?? 0), (int) ($data['conversation_id'] ?? 0)),
                'call_initiate' => $this->handleCallInitiate($userId, $data),
                'call_accept', 'call_reject', 'call_offer', 'call_answer', 'call_ice_candidate', 'call_end', 'call_media_state' => $this->handleCallSignal($userId, $type, $data),
                default => null,
            };
        } catch (\Throwable $e) {
            $this->log("Error handling {$type} from user {$userId}: " . $e->getMessage());
            $this->sendJson($id, ['type' => 'error', 'error' => 'Real-time action failed.']);
        }
    }

    private function authenticateClient(int $id, string $rawToken): void
    {
        if ($rawToken === '') {
            $this->sendJson($id, ['type' => 'auth_error', 'error' => 'Missing WebSocket token.']);
            $this->disconnectClient($id);
            return;
        }

        $pdo = $this->db();
        $hash = SecurityService::hashToken($rawToken);
        $stmt = $pdo->prepare(
            'SELECT s.id AS session_id, s.user_id, s.is_revoked, s.expires_at,
                    d.is_banned AS device_banned, u.status AS user_status
             FROM user_sessions s
             INNER JOIN devices d ON d.id = s.device_id
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.ws_token_hash = :wth LIMIT 1'
        );
        $stmt->execute(['wth' => $hash]);
        $row = $stmt->fetch();

        if (
            !$row ||
            (int) $row['is_revoked'] === 1 ||
            (int) $row['device_banned'] === 1 ||
            $row['user_status'] !== 'active' ||
            strtotime((string) $row['expires_at']) < time()
        ) {
            $this->sendJson($id, ['type' => 'auth_error', 'error' => 'Invalid or expired session.']);
            $this->disconnectClient($id);
            return;
        }

        $userId = (int) $row['user_id'];
        $sessionId = (int) $row['session_id'];

        $this->clients[$id]['user_id'] = $userId;
        $this->clients[$id]['session_id'] = $sessionId;

        $wasOffline = empty($this->userClients[$userId]);
        $this->userClients[$userId][$id] = true;

        if ($wasOffline) {
            $now = date('Y-m-d H:i:s');
            $pdo->prepare('UPDATE users SET is_online = 1, last_seen_at = :now WHERE id = :id')
                ->execute(['now' => $now, 'id' => $userId]);
            $this->broadcastPresence($pdo, $userId, true, $now);
        }

        $this->sendJson($id, [
            'type' => 'auth_ok',
            'user_id' => $userId,
            'online_peers' => $this->getOnlinePeerIds($pdo, $userId),
        ]);
    }

    private function handleTyping(int $userId, int $conversationId, bool $isTyping): void
    {
        if ($conversationId <= 0) {
            return;
        }
        $pdo = $this->db();
        if (!Conversation::isMember($pdo, $conversationId, $userId)) {
            return;
        }
        $otherIds = Conversation::getOtherMemberIds($pdo, $conversationId, $userId);
        if (empty($otherIds)) {
            return;
        }
        $senderName = null;
        $stmt = $pdo->prepare('SELECT display_name FROM users WHERE id = :uid LIMIT 1');
        $stmt->execute(['uid' => $userId]);
        $nameVal = $stmt->fetchColumn();
        if ($nameVal !== false) {
            $senderName = (string) $nameVal;
        }
        $payload = [
            'type' => $isTyping ? 'typing_start' : 'typing_stop',
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'display_name' => $senderName,
        ];
        foreach ($otherIds as $peerId) {
            $this->sendToUser($peerId, $payload);
        }
    }

    private function handleMessageDelivered(int $userId, int $messageId, int $conversationId): void
    {
        if ($messageId <= 0 || $conversationId <= 0) {
            return;
        }
        $pdo = $this->db();
        if (!Conversation::isMember($pdo, $conversationId, $userId)) {
            return;
        }
        $changed = Message::markMessageDelivered($pdo, $messageId, $userId);
        if ($changed) {
            $stmt = $pdo->prepare('SELECT sender_id FROM messages WHERE id = :mid LIMIT 1');
            $stmt->execute(['mid' => $messageId]);
            $senderId = (int) ($stmt->fetchColumn() ?: 0);
            if ($senderId > 0 && $senderId !== $userId) {
                $this->sendToUser($senderId, [
                    'type' => 'message_status',
                    'conversation_id' => $conversationId,
                    'message_id' => $messageId,
                    'status' => 'delivered',
                ]);
            }
        }
    }

    private function handleCallInitiate(int $callerId, array $data): void
    {
        $callUuid = (string) ($data['call_uuid'] ?? '');
        $conversationId = (int) ($data['conversation_id'] ?? 0);
        $callType = ((string) ($data['call_type'] ?? 'voice')) === 'video' ? 'video' : 'voice';

        if ($callUuid === '' || $conversationId <= 0) {
            return;
        }

        $pdo = $this->db();
        if (!Conversation::isMember($pdo, $conversationId, $callerId)) {
            return;
        }
        if (Conversation::getType($pdo, $conversationId) === 'group') {
            $this->sendToUser($callerId, ['type' => 'call_unavailable', 'call_uuid' => $callUuid, 'reason' => 'Voice and video calls are only available in direct chats.']);
            return;
        }
        $calleeId = Conversation::getOtherMemberId($pdo, $conversationId, $callerId);
        if (!$calleeId) {
            return;
        }

        $block = Conversation::isBlockedBetween($pdo, $callerId, $calleeId);
        if ($block['any_blocked']) {
            $this->sendToUser($callerId, ['type' => 'call_unavailable', 'call_uuid' => $callUuid, 'reason' => 'User cannot be called.']);
            return;
        }

        if (empty($this->userClients[$calleeId])) {
            $this->sendToUser($callerId, ['type' => 'call_unavailable', 'call_uuid' => $callUuid, 'reason' => 'User is currently offline.']);
            return;
        }

        if (isset($this->activeUserCalls[$calleeId])) {
            $this->sendToUser($callerId, ['type' => 'call_busy', 'call_uuid' => $callUuid]);
            return;
        }

        $caller = User::findById($pdo, $callerId);
        $this->activeUserCalls[$callerId] = $callUuid;
        $this->activeUserCalls[$calleeId] = $callUuid;

        $this->sendToUser($calleeId, [
            'type' => 'incoming_call',
            'call_uuid' => $callUuid,
            'conversation_id' => $conversationId,
            'call_type' => $callType,
            'caller' => $caller ? User::toPublicArray($caller, false) : ['id' => $callerId],
        ]);

        $this->sendToUser($callerId, [
            'type' => 'call_ringing',
            'call_uuid' => $callUuid,
            'callee_id' => $calleeId,
        ]);
    }

    private function handleCallSignal(int $senderId, string $type, array $data): void
    {
        $callUuid = (string) ($data['call_uuid'] ?? '');
        $targetUserId = (int) ($data['target_user_id'] ?? 0);
        if ($callUuid === '' || $targetUserId <= 0) {
            return;
        }

        if (in_array($type, ['call_reject', 'call_end'], true)) {
            if (($this->activeUserCalls[$senderId] ?? '') === $callUuid) {
                unset($this->activeUserCalls[$senderId]);
            }
            if (($this->activeUserCalls[$targetUserId] ?? '') === $callUuid) {
                unset($this->activeUserCalls[$targetUserId]);
            }
        }

        $forward = $data;
        $forward['from_user_id'] = $senderId;
        $this->sendToUser($targetUserId, $forward);
    }

    private function broadcastPresence(\PDO $pdo, int $userId, bool $isOnline, string $lastSeen): void
    {
        $peerIds = $this->getAllPeerIds($pdo, $userId);
        foreach ($peerIds as $peerId) {
            $this->sendToUser($peerId, [
                'type' => 'presence',
                'user_id' => $userId,
                'is_online' => $isOnline,
                'last_seen_at' => $lastSeen,
            ]);
        }
    }

    private function getAllPeerIds(\PDO $pdo, int $userId): array
    {
        $stmt = $pdo->prepare(
            'SELECT DISTINCT cm2.user_id
             FROM conversation_members cm1
             INNER JOIN conversation_members cm2 ON cm2.conversation_id = cm1.conversation_id AND cm2.user_id != cm1.user_id
             WHERE cm1.user_id = :uid'
        );
        $stmt->execute(['uid' => $userId]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
    }

    private function getOnlinePeerIds(\PDO $pdo, int $userId): array
    {
        $peers = $this->getAllPeerIds($pdo, $userId);
        return array_values(array_filter($peers, fn (int $pid): bool => !empty($this->userClients[$pid])));
    }

    private function disconnectClient(int $id): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $client = $this->clients[$id];
        @fclose($client['socket']);
        unset($this->clients[$id]);

        $userId = $client['user_id'] ?? null;
        if ($userId !== null) {
            unset($this->userClients[$userId][$id]);
            if (empty($this->userClients[$userId])) {
                unset($this->userClients[$userId]);

                // If user dropped mid-call, notify peer call ended
                if (isset($this->activeUserCalls[$userId])) {
                    $callUuid = $this->activeUserCalls[$userId];
                    unset($this->activeUserCalls[$userId]);
                    foreach ($this->activeUserCalls as $otherUid => $otherCall) {
                        if ($otherCall === $callUuid) {
                            unset($this->activeUserCalls[$otherUid]);
                            $this->sendToUser($otherUid, [
                                'type' => 'call_end',
                                'call_uuid' => $callUuid,
                                'from_user_id' => $userId,
                                'reason' => 'disconnected',
                            ]);
                        }
                    }
                }

                try {
                    $pdo = $this->db();
                    $now = date('Y-m-d H:i:s');
                    $pdo->prepare('UPDATE users SET is_online = 0, last_seen_at = :now WHERE id = :id')
                        ->execute(['now' => $now, 'id' => $userId]);
                    $this->broadcastPresence($pdo, $userId, false, $now);
                } catch (\Throwable $e) {
                    $this->log('Disconnect presence update failed: ' . $e->getMessage());
                }
            }
        }
    }

    private function runHousekeeping(): void
    {
        $now = time();
        foreach (array_keys($this->clients) as $id) {
            $c = $this->clients[$id] ?? null;
            if (!$c) {
                continue;
            }
            if (($now - (int) $c['last_seen']) > self::HEARTBEAT_TIMEOUT) {
                $this->disconnectClient($id);
            } elseif ($c['handshake']) {
                // Send RFC 6455 Ping frame
                $this->sendRawFrame($id, 'ping', 0x9);
            }
        }
    }

    private function sendToUser(int $userId, array $payload): void
    {
        foreach (array_keys($this->userClients[$userId] ?? []) as $cid) {
            $this->sendJson($cid, $payload);
        }
    }

    private function sendJson(int $id, array $payload): void
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded !== false) {
            $this->sendRawFrame($id, $encoded, 0x1);
        }
    }

    private function sendRawFrame(int $id, string $payload, int $opcode = 0x1): void
    {
        if (!isset($this->clients[$id])) {
            return;
        }
        $frame = $this->encodeFrame($payload, $opcode);
        $written = @fwrite($this->clients[$id]['socket'], $frame);
        if ($written === false) {
            $this->disconnectClient($id);
        }
    }

    private function encodeFrame(string $payload, int $opcode = 0x1): string
    {
        $b1 = 0x80 | ($opcode & 0x0F);
        $len = strlen($payload);

        if ($len <= 125) {
            return pack('CC', $b1, $len) . $payload;
        }
        if ($len <= 65535) {
            return pack('CCn', $b1, 126, $len) . $payload;
        }
        return pack('CCJ', $b1, 127, $len) . $payload;
    }

    private function decodeFrame(string &$buffer): ?array
    {
        $bufLen = strlen($buffer);
        if ($bufLen < 2) {
            return null;
        }

        $b1 = ord($buffer[0]);
        $b2 = ord($buffer[1]);
        $opcode = $b1 & 0x0F;
        $isMasked = ($b2 & 0x80) !== 0;
        $payloadLen = $b2 & 0x7F;
        $offset = 2;

        if ($payloadLen === 126) {
            if ($bufLen < 4) {
                return null;
            }
            $unpacked = unpack('nlen', substr($buffer, 2, 2));
            $payloadLen = (int) $unpacked['len'];
            $offset = 4;
        } elseif ($payloadLen === 127) {
            if ($bufLen < 10) {
                return null;
            }
            $unpacked = unpack('Jlen', substr($buffer, 2, 8));
            $payloadLen = (int) $unpacked['len'];
            $offset = 10;
        }

        $maskLen = $isMasked ? 4 : 0;
        $totalLen = $offset + $maskLen + $payloadLen;
        if ($bufLen < $totalLen) {
            return null;
        }

        $maskKey = $isMasked ? substr($buffer, $offset, 4) : '';
        $payload = substr($buffer, $offset + $maskLen, $payloadLen);
        $buffer = substr($buffer, $totalLen);

        if ($isMasked) {
            $unmasked = '';
            for ($i = 0; $i < $payloadLen; $i++) {
                $unmasked .= $payload[$i] ^ $maskKey[$i % 4];
            }
            $payload = $unmasked;
        }

        return [
            'opcode' => $opcode,
            'payload' => $payload,
        ];
    }

    private function log(string $message): void
    {
        echo '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    }
}

try {
    $server = new DeeWebSocketServer();
    $server->run();
} catch (\Throwable $e) {
    fwrite(STDERR, '[FATAL] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
