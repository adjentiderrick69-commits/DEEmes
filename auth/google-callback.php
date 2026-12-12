<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Config\Database;
use App\Controllers\AuthController;
use App\Middleware\RateLimitMiddleware;
use App\Services\GoogleAuthService;

start_secure_session();
send_security_headers();
RateLimitMiddleware::enforce('google_callback', 30, 300);

$error = (string) ($_GET['error'] ?? '');
if ($error !== '') {
    $_SESSION['auth_error'] = 'Google sign-in was cancelled or denied (' . $error . ').';
    header('Location: ' . app_url('public/login.php'));
    exit;
}

$code = trim((string) ($_GET['code'] ?? ''));
$state = trim((string) ($_GET['state'] ?? ''));
$expectedState = (string) ($_SESSION['google_oauth_state'] ?? '');
$purpose = (string) ($_SESSION['google_oauth_purpose'] ?? 'signin');
$startedAt = (int) ($_SESSION['google_oauth_started_at'] ?? 0);

unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_purpose'], $_SESSION['google_oauth_started_at']);

if ($code === '' || $state === '' || $expectedState === '' || !hash_equals($expectedState, $state) || (time() - $startedAt) > 600) {
    $_SESSION['auth_error'] = 'Invalid or expired Google sign-in session. Please try again.';
    header('Location: ' . app_url('public/login.php'));
    exit;
}

try {
    $googleProfile = GoogleAuthService::exchangeCodeForProfile($code);

    // Handle Chat Lock secure recovery via Google re-authentication
    if ($purpose === 'lock_recovery' && !empty($_SESSION['user_id'])) {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT google_id FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => (int) $_SESSION['user_id']]);
        $row = $stmt->fetch();

        if ($row && hash_equals((string) $row['google_id'], (string) $googleProfile['google_id'])) {
            $_SESSION['chat_lock_recovery_verified_until'] = time() + 600;
            header('Location: ' . app_url('index.php?lock_recovery=ready'));
            exit;
        }
        $_SESSION['auth_error'] = 'Google account mismatch during Chat Lock recovery.';
        header('Location: ' . app_url('index.php'));
        exit;
    }

    AuthController::completeGoogleSignIn($googleProfile);
    header('Location: ' . app_url('index.php'));
    exit;
} catch (\Throwable $e) {
    $_SESSION['auth_error'] = $e->getMessage();
    header('Location: ' . app_url('public/login.php'));
    exit;
}
