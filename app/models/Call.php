<?php
declare(strict_types=1);

namespace App\Models;

use App\Services\SecurityService;
use PDO;

final class Call
{
    public static function create(PDO $pdo, int $conversationId, int $callerId, int $calleeId, string $callType): array
    {
        $callType = $callType === 'video' ? 'video' : 'voice';
        $uuid = SecurityService::generateUuidV4();

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO calls (call_uuid, conversation_id, caller_id, callee_id, call_type, status)
                 VALUES (:uuid, :cid, :caller, :callee, :ctype, "ringing")'
            );
            $ins->execute([
                'uuid' => $uuid,
                'cid' => $conversationId,
                'caller' => $callerId,
                'callee' => $calleeId,
                'ctype' => $callType,
            ]);
            $callId = (int) $pdo->lastInsertId();

            $insP = $pdo->prepare(
                'INSERT INTO call_participants (call_id, user_id, role, joined_at) VALUES (:call_id, :uid, :role, :joined)'
            );
            $insP->execute(['call_id' => $callId, 'uid' => $callerId, 'role' => 'caller', 'joined' => date('Y-m-d H:i:s')]);
            $insP->execute(['call_id' => $callId, 'uid' => $calleeId, 'role' => 'callee', 'joined' => null]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'id' => $callId,
            'call_uuid' => $uuid,
            'conversation_id' => $conversationId,
            'caller_id' => $callerId,
            'callee_id' => $calleeId,
            'call_type' => $callType,
            'status' => 'ringing',
        ];
    }

    public static function markOngoing(PDO $pdo, string $callUuid, int $userId): ?array
    {
        $call = self::findByUuid($pdo, $callUuid);
        if (!$call) {
            return null;
        }
        $pdo->prepare('UPDATE calls SET status = "ongoing", started_at = COALESCE(started_at, NOW()) WHERE id = :id')
            ->execute(['id' => $call['id']]);
        $pdo->prepare('UPDATE call_participants SET joined_at = COALESCE(joined_at, NOW()) WHERE call_id = :cid AND user_id = :uid')
            ->execute(['cid' => $call['id'], 'uid' => $userId]);
        return self::findByUuid($pdo, $callUuid);
    }

    public static function finish(PDO $pdo, string $callUuid, string $finalStatus): ?array
    {
        $allowed = ['ended', 'rejected', 'missed', 'busy', 'failed'];
        if (!in_array($finalStatus, $allowed, true)) {
            $finalStatus = 'ended';
        }
        $call = self::findByUuid($pdo, $callUuid);
        if (!$call) {
            return null;
        }
        $duration = 0;
        if (!empty($call['started_at'])) {
            $duration = max(0, time() - strtotime((string) $call['started_at']));
        }
        $pdo->prepare(
            'UPDATE calls SET status = :st, ended_at = NOW(), duration_seconds = :dur WHERE id = :id'
        )->execute(['st' => $finalStatus, 'dur' => $duration, 'id' => $call['id']]);
        $pdo->prepare('UPDATE call_participants SET left_at = COALESCE(left_at, NOW()) WHERE call_id = :cid')
            ->execute(['cid' => $call['id']]);

        $call['status'] = $finalStatus;
        $call['duration_seconds'] = $duration;
        return $call;
    }

    public static function findByUuid(PDO $pdo, string $callUuid): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM calls WHERE call_uuid = :uuid LIMIT 1');
        $stmt->execute(['uuid' => $callUuid]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function listHistory(PDO $pdo, int $userId, int $limit = 30): array
    {
        $stmt = $pdo->prepare(
            'SELECT c.call_uuid, c.conversation_id, c.caller_id, c.callee_id, c.call_type, c.status,
                    c.duration_seconds, c.started_at, c.ended_at, c.created_at,
                    u.id AS peer_id, u.display_name AS peer_name, u.user_code AS peer_code
             FROM calls c
             INNER JOIN users u ON u.id = IF(c.caller_id = :uid1, c.callee_id, c.caller_id)
             WHERE c.caller_id = :uid2 OR c.callee_id = :uid3
             ORDER BY c.created_at DESC
             LIMIT :lim'
        );
        $stmt->bindValue('uid1', $userId, PDO::PARAM_INT);
        $stmt->bindValue('uid2', $userId, PDO::PARAM_INT);
        $stmt->bindValue('uid3', $userId, PDO::PARAM_INT);
        $stmt->bindValue('lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }
}
