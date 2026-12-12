<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Models\Conversation;
use App\Services\SecurityService;

final class ReportController
{
    private const ALLOWED_REASONS = [
        'Spam or scam',
        'Harassment or abuse',
        'Inappropriate content',
        'Impersonation',
        'Privacy violation',
        'Other',
    ];

    public static function create(array $user): void
    {
        $body = read_json_body();
        $reportedUserId = (int) ($body['reported_user_id'] ?? 0);
        $conversationId = !empty($body['conversation_id']) ? (int) $body['conversation_id'] : null;
        $messageId = !empty($body['message_id']) ? (int) $body['message_id'] : null;
        $reason = SecurityService::sanitizePlainText((string) ($body['reason'] ?? ''), 120);
        $details = SecurityService::sanitizePlainText((string) ($body['details'] ?? ''), 1000);

        if ($reportedUserId <= 0 || $reportedUserId === (int) $user['id']) {
            json_response(['ok' => false, 'error' => 'Invalid reported user.'], 422);
        }
        if ($reason === '') {
            json_response(['ok' => false, 'error' => 'Please select a reason for this report.'], 422);
        }
        if (!in_array($reason, self::ALLOWED_REASONS, true)) {
            $reason = mb_substr($reason, 0, 120);
        }

        $pdo = Database::getConnection();
        if ($conversationId !== null && !Conversation::isMember($pdo, $conversationId, (int) $user['id'])) {
            $conversationId = null;
        }
        if ($messageId !== null) {
            $chk = $pdo->prepare('SELECT conversation_id FROM messages WHERE id = :mid LIMIT 1');
            $chk->execute(['mid' => $messageId]);
            $msgConv = $chk->fetchColumn();
            if ($msgConv === false || !Conversation::isMember($pdo, (int) $msgConv, (int) $user['id'])) {
                $messageId = null;
            } else {
                $conversationId = (int) $msgConv;
            }
        }

        $stmt = $pdo->prepare(
            'INSERT INTO message_reports (reporter_id, reported_user_id, message_id, conversation_id, reason, details)
             VALUES (:rep, :target, :mid, :cid, :reason, :details)'
        );
        $stmt->execute([
            'rep' => $user['id'],
            'target' => $reportedUserId,
            'mid' => $messageId,
            'cid' => $conversationId,
            'reason' => $reason,
            'details' => $details ?: null,
        ]);

        json_response([
            'ok' => true,
            'report_id' => (int) $pdo->lastInsertId(),
            'message' => 'Report submitted for moderation review.',
        ], 201);
    }
}
