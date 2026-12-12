<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WebSocketBridge;

final class CallController
{
    public static function iceConfig(): void
    {
        json_response([
            'ok' => true,
            'ice_servers' => app_config('webrtc.ice_servers', [
                ['urls' => ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302']],
            ]),
        ]);
    }

    public static function start(array $user): void
    {
        $body = read_json_body();
        $convId = (int) ($body['conversation_id'] ?? 0);
        $callType = ((string) ($body['call_type'] ?? 'voice')) === 'video' ? 'video' : 'voice';

        $pdo = Database::getConnection();
        if (!Conversation::isMember($pdo, $convId, (int) $user['id'])) {
            json_response(['ok' => false, 'error' => 'Conversation not found.'], 404);
        }
        if (Conversation::getType($pdo, $convId) === 'group') {
            json_response(['ok' => false, 'error' => 'Voice and video calls are only available in direct chats.'], 400);
        }

        $peerId = Conversation::getOtherMemberId($pdo, $convId, (int) $user['id']);
        if (!$peerId) {
            json_response(['ok' => false, 'error' => 'Call recipient not found.'], 404);
        }

        $block = Conversation::isBlockedBetween($pdo, (int) $user['id'], $peerId);
        if ($block['any_blocked']) {
            json_response(['ok' => false, 'error' => 'Cannot place a call in a blocked conversation.'], 403);
        }

        $call = Call::create($pdo, $convId, (int) $user['id'], $peerId, $callType);
        json_response(['ok' => true, 'call' => $call], 201);
    }

    public static function updateStatus(array $user): void
    {
        $body = read_json_body();
        $callUuid = trim((string) ($body['call_uuid'] ?? ''));
        $status = (string) ($body['status'] ?? 'ended');

        $pdo = Database::getConnection();
        $call = Call::findByUuid($pdo, $callUuid);
        if (!$call || ((int) $call['caller_id'] !== (int) $user['id'] && (int) $call['callee_id'] !== (int) $user['id'])) {
            json_response(['ok' => false, 'error' => 'Call not found.'], 404);
        }

        if ($status === 'ongoing') {
            $updated = Call::markOngoing($pdo, $callUuid, (int) $user['id']);
            json_response(['ok' => true, 'call' => $updated]);
        }

        $finished = Call::finish($pdo, $callUuid, $status);

        // Log a neat call summary message inside the conversation
        if ($finished && !in_array($call['status'], ['ended', 'rejected', 'missed', 'busy', 'failed'], true)) {
            $labelType = $finished['call_type'] === 'video' ? 'Video call' : 'Voice call';
            $dur = (int) ($finished['duration_seconds'] ?? 0);
            $summary = match ($finished['status']) {
                'rejected' => "{$labelType} declined",
                'missed' => "Missed {$labelType}",
                'busy' => "{$labelType} (Busy)",
                default => $dur > 0
                    ? sprintf('%s · %02d:%02d', $labelType, intdiv($dur, 60), $dur % 60)
                    : "{$labelType} ended",
            };

            try {
                $msg = Message::create($pdo, (int) $finished['conversation_id'], (int) $finished['caller_id'], 'call', $summary);
                $members = Conversation::getMemberIds($pdo, (int) $finished['conversation_id']);
                WebSocketBridge::publish($members, [
                    'type' => 'new_message',
                    'conversation_id' => (int) $finished['conversation_id'],
                    'message' => $msg,
                ]);
            } catch (\Throwable) {
                // Non-fatal
            }
        }

        json_response(['ok' => true, 'call' => $finished]);
    }

    public static function history(array $user): void
    {
        $pdo = Database::getConnection();
        json_response([
            'ok' => true,
            'calls' => Call::listHistory($pdo, (int) $user['id'], 30),
        ]);
    }
}
