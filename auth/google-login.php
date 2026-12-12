<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Middleware\RateLimitMiddleware;
use App\Services\GoogleAuthService;

start_secure_session();
send_security_headers();
RateLimitMiddleware::enforce('google_login_init', 25, 300);

$purpose = (string) ($_GET['purpose'] ?? 'signin');
if (!in_array($purpose, ['signin', 'lock_recovery'], true)) {
    $purpose = 'signin';
}

if (!GoogleAuthService::isConfigured()) {
    $_SESSION['auth_error'] = 'Google OAuth 2.0 is not configured yet. Please add GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in your .env file.';
    header('Location: ' . app_url('public/login.php'));
    exit;
}

$state = bin2hex(random_bytes(24));
$_SESSION['google_oauth_state'] = $state;
$_SESSION['google_oauth_purpose'] = $purpose;
$_SESSION['google_oauth_started_at'] = time();

$prompt = $purpose === 'lock_recovery' ? 'consent select_account' : 'select_account';
$authUrl = GoogleAuthService::buildAuthorizationUrl($state, $prompt);

header('Location: ' . $authUrl);
exit;
