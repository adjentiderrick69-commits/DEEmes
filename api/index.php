<?php
declare(strict_types=1);

/**
 * DEE MESSAGING - Unified REST API Router
 * Supports both clean URLs (/api/messages/send via .htaccess)
 * and direct query routing (/api/index.php?route=/messages/send).
 */

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\CallController;
use App\Controllers\ConversationController;
use App\Controllers\GroupController;
use App\Controllers\LockController;
use App\Controllers\MessageController;
use App\Controllers\ProfileController;
use App\Controllers\ReportController;
use App\Controllers\StickerController;
use App\Controllers\UserController;
use App\Middleware\AdminAuthMiddleware;
use App\Middleware\AuthMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RateLimitMiddleware;

start_secure_session();
send_security_headers();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$route = (string) ($_GET['route'] ?? '');
if ($route === '' && !empty($_SERVER['PATH_INFO'])) {
    $route = (string) $_SERVER['PATH_INFO'];
}
$route = '/' . trim($route, '/');

if ($method !== 'GET' && $method !== 'HEAD' && $method !== 'OPTIONS') {
    CsrfMiddleware::requireValidToken();
}

// ============================================================================
// Administrator API Routes (Strict Server-Side Admin Role Enforcement)
// ============================================================================
if (str_starts_with($route, '/admin/')) {
    $admin = AdminAuthMiddleware::requireAdmin(true);
    RateLimitMiddleware::enforce('admin_api', 180, 60, 'admin:' . $admin['id']);

    match ([$method, $route]) {
        ['GET', '/admin/stats'] => AdminController::stats($admin),
        ['GET', '/admin/users'] => AdminController::listUsers($admin),
        ['POST', '/admin/users/status'] => AdminController::updateUserStatus($admin),
        ['GET', '/admin/devices'] => AdminController::listDevicesAndSessions($admin),
        ['GET', '/admin/locations'] => AdminController::listDeviceLocations($admin),
        ['GET', '/admin/locations/user-history'] => AdminController::userLocationHistory($admin),
        ['POST', '/admin/sessions/revoke'] => AdminController::revokeSession($admin),
        ['POST', '/admin/devices/ban'] => AdminController::setDeviceBan($admin),
        ['GET', '/admin/badges'] => AdminController::listBadges($admin),
        ['POST', '/admin/badges/create'] => AdminController::createBadge($admin),
        ['POST', '/admin/badges/assign'] => AdminController::assignBadge($admin),
        ['GET', '/admin/reports'] => AdminController::listReports($admin),
        ['POST', '/admin/reports/resolve'] => AdminController::resolveReport($admin),
        ['GET', '/admin/actions'] => AdminController::listAuditLogs($admin),
        ['POST', '/admin/settings'] => AdminController::updateSettings($admin),
        ['POST', '/admin/cleanup'] => AdminController::runCleanupNow($admin),
        default => json_response(['ok' => false, 'error' => 'Admin endpoint not found.'], 404),
    };
}

// ============================================================================
// Authenticated User API Routes
// ============================================================================
$user = AuthMiddleware::requireUser(true);
RateLimitMiddleware::enforce('user_api', 240, 60, 'user:' . $user['id']);

match ([$method, $route]) {
    // Auth & Sessions
    ['GET', '/ws-token'] => AuthController::getWsToken($user),
    ['GET', '/sessions'] => AuthController::listMySessions($user),
    ['POST', '/sessions/revoke'] => AuthController::revokeMySession($user),

    // Profile
    ['GET', '/profile'] => ProfileController::me($user),
    ['POST', '/profile/update'] => ProfileController::update($user),
    ['POST', '/profile/avatar'] => ProfileController::uploadAvatar($user),
    ['POST', '/profile/avatar/remove'] => ProfileController::removeAvatar($user),

    // User Discovery & Blocking
    ['GET', '/users/search'] => UserController::search($user),
    ['GET', '/users/by-code'] => UserController::findByCode($user),
    ['GET', '/users/profile'] => UserController::profile($user),
    ['POST', '/users/block'] => UserController::blockUser($user),
    ['POST', '/users/unblock'] => UserController::unblockUser($user),

    // Conversations & Notifications
    ['GET', '/conversations'] => ConversationController::index($user),
    ['POST', '/conversations/start'] => ConversationController::start($user),
    ['POST', '/conversations/mute'] => ConversationController::toggleMute($user),
    ['GET', '/notifications'] => ConversationController::notifications($user),
    ['POST', '/notifications/read'] => ConversationController::markNotificationsRead($user),

    // Groups (Create, Discover, Join & Manage)
    ['GET', '/groups/discover'] => GroupController::discover($user),
    ['POST', '/groups/create'] => (static function () use ($user): void {
        RateLimitMiddleware::enforce('create_group', 15, 300, 'user:' . $user['id']);
        GroupController::create($user);
    })(),
    ['POST', '/groups/join'] => (static function () use ($user): void {
        RateLimitMiddleware::enforce('join_group', 30, 300, 'user:' . $user['id']);
        GroupController::join($user);
    })(),
    ['GET', '/groups/details'] => GroupController::details($user),
    ['POST', '/groups/update'] => GroupController::update($user),
    ['POST', '/groups/avatar'] => GroupController::uploadAvatar($user),
    ['POST', '/groups/avatar/remove'] => GroupController::removeAvatar($user),
    ['POST', '/groups/invite/regenerate'] => GroupController::regenerateInvite($user),
    ['POST', '/groups/members/add'] => GroupController::addMember($user),
    ['POST', '/groups/members/remove'] => GroupController::removeMember($user),
    ['POST', '/groups/members/role'] => GroupController::setMemberRole($user),
    ['POST', '/groups/leave'] => GroupController::leave($user),
    ['POST', '/groups/delete'] => GroupController::delete($user),

    // Messages, Attachments, Reactions, Stickers
    ['GET', '/messages'] => MessageController::list($user),
    ['POST', '/messages/send'] => (static function () use ($user): void {
        RateLimitMiddleware::enforce('send_msg', 60, 60, 'user:' . $user['id']);
        MessageController::sendTextOrSticker($user);
    })(),
    ['POST', '/messages/upload'] => (static function () use ($user): void {
        RateLimitMiddleware::enforce('upload_msg', 30, 60, 'user:' . $user['id']);
        MessageController::sendAttachment($user);
    })(),
    ['POST', '/messages/read'] => MessageController::markRead($user),
    ['POST', '/messages/react'] => MessageController::react($user),
    ['POST', '/messages/delete'] => MessageController::delete($user),
    ['GET', '/stickers'] => StickerController::index(),

    // Chat Locking & Privacy
    ['GET', '/locks/status'] => LockController::status($user),
    ['POST', '/locks/setup-pin'] => LockController::setupPin($user),
    ['POST', '/locks/unlock'] => (static function () use ($user): void {
        RateLimitMiddleware::enforce('lock_pin', 12, 300, 'user:' . $user['id']);
        LockController::unlock($user);
    })(),
    ['POST', '/locks/relock'] => LockController::relock(),
    ['POST', '/locks/recover'] => LockController::recoverPin($user),
    ['POST', '/locks/conversation/lock'] => LockController::lockConversation($user),
    ['POST', '/locks/conversation/unlock'] => LockController::unlockConversation($user),

    // Calls (WebRTC metadata & ICE config)
    ['GET', '/calls/ice-config'] => CallController::iceConfig(),
    ['POST', '/calls/start'] => CallController::start($user),
    ['POST', '/calls/status'] => CallController::updateStatus($user),
    ['GET', '/calls/history'] => CallController::history($user),

    // Moderation Reports
    ['POST', '/reports'] => ReportController::create($user),

    default => json_response(['ok' => false, 'error' => 'API endpoint not found: ' . $route], 404),
};
