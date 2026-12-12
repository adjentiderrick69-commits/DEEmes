<?php
declare(strict_types=1);

/**
 * DEE MESSAGING - Scheduled Automatic Message Expiration Cron Job
 *
 * Deletes messages and attachments older than the configured retention period
 * (default: 72 hours / 3 days, configurable via Admin Dashboard).
 *
 * Recommended crontab (every 15 minutes):
 *   *\/15 * * * * /usr/bin/php /path/to/DEE-MESSAGING/cron/cleanup_expired_messages.php >> /path/to/DEE-MESSAGING/storage/logs/cleanup.log 2>&1
 *
 * Windows Task Scheduler:
 *   Program: C:\xampp\php\php.exe
 *   Arguments: C:\path\to\DEE-MESSAGING\cron\cleanup_expired_messages.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script must be executed via CLI cron/task scheduler.\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Config\Database;
use App\Services\MessageCleanupService;

try {
    $pdo = Database::getConnection();
    $stats = MessageCleanupService::purgeExpired($pdo);
    echo sprintf(
        "[%s] Cleanup complete: deleted %d expired message(s), %d file(s) (retention: %dh).\n",
        date('Y-m-d H:i:s'),
        $stats['deleted_messages'],
        $stats['deleted_files'],
        $stats['retention_hours']
    );
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Cleanup failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
